<?php

use forum\data\post\Post;
use forum\data\post\PostAction;
use forum\data\post\ViewablePostList;
use forum\data\thread\Thread;
use forum\page\ThreadPage;
use forum\system\thread\ThreadStructuredData;
use wcf\data\user\User;

require_once __DIR__ . '/permissions.php';

/** Unlike the thread page, this passes hidden posts, too. */
function structuredData(int $threadID, int $limit = 0, int $offset = 0, string $order = 'ASC', array $data = []): ThreadStructuredData
{
    newRequest();
    $thread = new Thread($threadID);
    $posts = new ViewablePostList();
    $posts->getConditionBuilder()->add('post.threadID = ?', [$threadID]);
    $posts->sqlOrderBy = "post.time $order, post.postID $order";
    $posts->sqlLimit = $limit;
    $posts->sqlOffset = $offset;
    $posts->readObjects();

    return new ThreadStructuredData(new Thread(null, $data + $thread->getData()), $posts, $thread->getLink());
}

function checkStructuredData(): void
{
    $boardID = modBoard('Structured');
    $threadID = modThread($boardID, 'Topic <1> & more', 'alice', 100);
    $firstPostID = (new Thread($threadID))->firstPostID;
    $replyID = modReply($threadID, 'bob', 90);
    $guestID = modReply($threadID, 'bob', 80);
    $set = static function (int $postID, array $data): void {
        foreach ($data as $column => $value) {
            sqlRowsAffected("UPDATE forum1_post SET $column = ? WHERE postID = ?", [$value, $postID]);
        }
    };
    $texts = static fn(?array $data): array => array_column($data['comment'] ?? [], 'text');
    $set($firstPostID, ['message' => '<p>First</p>']);
    $set($guestID, ['userID' => null, 'username' => 'Visitor']);

    signInGuest();
    $link = (new Thread($threadID))->getLink();
    $person = static fn(string $name): array => ['@type' => 'Person', 'name' => $name, 'url' => User::getUserByUsername($name)->getLink()];
    $comment = static fn(int $postID, array $author, int $age): array => [
        '@type' => 'Comment',
        'url' => (new Post($postID))->getLink(),
        'author' => $author,
        'datePublished' => gmdate('Y-m-d\TH:i:s+00:00', TIME_NOW - $age),
        'text' => "Reply $age",
    ];
    $reply = $comment($replyID, $person('bob'), 90);
    $guestReply = $comment($guestID, ['@type' => 'Person', 'name' => 'Visitor'], 80);
    $thread = [
        '@context' => 'https://schema.org',
        '@type' => 'DiscussionForumPosting',
        'headline' => 'Topic <1> & more',
        'url' => $link,
        'author' => $person('alice'),
        'datePublished' => gmdate('Y-m-d\TH:i:s+00:00', TIME_NOW - 100),
        'text' => 'First',
        'commentCount' => 2,
    ];
    expectSame($thread + ['comment' => [$reply, $guestReply]], structuredData($threadID)->getData(), 'A thread with its replies');
    expectSame($thread, structuredData($threadID, 1)->getData(), 'A page without replies');
    expectSame($thread + ['comment' => [$guestReply]], structuredData($threadID, 2, 2)->getData(), 'Page 2 still describes the first post');
    expectSame($thread + ['comment' => [$guestReply, $reply]], structuredData($threadID, 2, 0, 'DESC')->getData(), 'The newest posts come first');

    foreach (['guest' => 1, 'bob' => 0] as $viewer => $expected) {
        $viewer === 'guest' ? signInGuest() : signIn($viewer);
        $html = (string)attempt(static fn() => renderPage(ThreadPage::class, ['id' => $threadID]));
        expectSame($expected, preg_match_all('~<script type="application/ld\+json">(\{"@context":"https://schema.org","@type":"DiscussionForumPosting".*?)</script>~', $html, $matches), "Structured data on the page of $viewer");
        if ($expected) {
            expectSame($thread + ['comment' => [$reply, $guestReply]], json_decode($matches[1][0] ?? '', true), 'The page contains the data');
        }
    }
    signInGuest();

    $set($firstPostID, ['message' => '<p>&lt;/script&gt;&lt;!-- &amp;</p>']);
    $data = structuredData($threadID, 0, 0, 'ASC', ['topic' => "</script> \xC3"]);
    $json = (string)$data->toJson();
    expectSame(0, preg_match('~[<>&]~', $json), "The message cannot end the script: $json");
    $decoded = json_decode($json, true);
    expectSame(["</script> \u{FFFD}", '</script><!-- &'], [$decoded['headline'] ?? null, $decoded['text'] ?? null], 'The text is unchanged after decoding');

    $spoiler = '<p>Before</p><woltlab-spoiler data-label=""><p>Secret</p></woltlab-spoiler>';
    $set($firstPostID, ['message' => $spoiler]);
    $set($replyID, ['message' => $spoiler]);
    $set($guestID, ['message' => "Before [spoiler='x']Secret[/spoiler] [spoiler]Secret", 'enableHtml' => 0]);
    $data = structuredData($threadID)->getData();
    foreach ([$data['text'] ?? '', ...$texts($data)] as $text) {
        expectSame([true, false], [str_starts_with($text, 'Before'), str_contains($text, 'Secret')], "Spoilers stay hidden: $text");
    }
    expectSame(2, count($texts($data)), 'Posts with spoilers are described');

    $set($firstPostID, ['message' => '<p>First</p>']);
    $set($guestID, ['message' => '<p>Visible</p>', 'enableHtml' => 1]);
    signIn('dev');
    $deletedID = modReply($threadID, 'alice', 70);
    $disabledID = modReply($threadID, 'alice', 60);
    (new PostAction([$deletedID], 'trash'))->executeAction();
    (new PostAction([$disabledID], 'disable'))->executeAction();
    $set($replyID, ['message' => '<p></p>']);
    acl($boardID, 'user', 3, ['canReadDeletedPost' => 1, 'canEnablePost' => 1, 'canReadDeletedThread' => 1, 'canEnableThread' => 1]);
    foreach (['bob' => true, 'guest' => false] as $viewer => $isModerator) {
        $isModerator ? signIn($viewer) : signInGuest();
        newRequest();
        expectSame([$isModerator, $isModerator], [(new Post($deletedID))->canRead(), (new Post($disabledID))->canRead()], "Hidden replies on the page of $viewer");
        $data = structuredData($threadID)->getData();
        expectSame([['Visible'], 2], [$texts($data), $data['commentCount'] ?? null], "Hidden and empty replies are left out for $viewer");

        foreach (['post' => $firstPostID, 'thread' => $threadID] as $table => $id) {
            foreach (['isDeleted', 'isDisabled'] as $column) {
                sqlRowsAffected("UPDATE forum1_$table SET $column = 1 WHERE {$table}ID = ?", [$id]);
                expectSame([null, null], [structuredData($threadID)->toJson(), structuredData($threadID, 1, 1)->toJson()], "No data for $viewer if the $table has $column");
                sqlRowsAffected("UPDATE forum1_$table SET $column = 0 WHERE {$table}ID = ?", [$id]);
            }
        }
    }

    $set($firstPostID, ['message' => '<p></p>']);
    expectSame(null, structuredData($threadID)->getData(), 'No data without a text');
    $set($firstPostID, ['message' => '<p>First</p>']);
    expectSame(true, structuredData($threadID)->getData() !== null, 'The thread is readable');
    acl($boardID, 'group', 1, ['canReadThread' => 0]);
    signInGuest();
    expectSame(null, structuredData($threadID)->getData(), 'No data for a hidden board');
}
