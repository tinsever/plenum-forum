<?php

use forum\data\board\BoardCache;
use forum\data\post\Post;
use forum\data\thread\Thread;
use forum\page;
use wcf\data\page\PageCache;
use wcf\system\WCF;

require_once __DIR__ . '/permissions.php';

/** Returns the values of the meta tags that link previews use. */
function metaTags(string $class, array $parameters): ?array
{
    $html = attempt(static fn() => renderPage($class, $parameters));
    if ($html === null) {
        return null;
    }
    $document = new DOMDocument();
    @$document->loadHTML('<?xml encoding="UTF-8">' . $html);
    $tags = [];
    foreach ($document->getElementsByTagName('meta') as $element) {
        $name = $element->getAttribute('property') ?: $element->getAttribute('name');
        $tags[$name] = $element->getAttribute('content');
    }

    return $tags;
}

function checkMetaTags(): void
{
    $suffix = ' - ' . WCF::getLanguage()->get(PAGE_TITLE);
    $boardID = modBoard('Preview', ['description' => "Plain & simple\nboard"]);
    $htmlID = modBoard('HTML', ['description' => '<b>Bold</b> &amp; more', 'descriptionUseHtml' => 1]);
    $metaID = modBoard('Meta', ['description' => 'Description', 'metaDescription' => 'For "search" engines']);
    $emptyID = modBoard('Empty');
    $threadID = modThread($boardID, 'Topic <1> & more', 'alice', 100);
    $firstPostID = (new Thread($threadID))->firstPostID;
    $replyID = modReply($threadID, 'alice', 90);
    $setMessage = static fn(int $postID, string $message) => sqlRowsAffected('UPDATE forum1_post SET message = ?, enableHtml = 1 WHERE postID = ?', [$message, $postID]);
    $setMessage($firstPostID, '<p>First &lt;b&gt; &amp; "line"</p><p>Second<br>third</p><woltlab-spoiler data-label="">Secret</woltlab-spoiler>');
    $setMessage($replyID, '<p>' . str_repeat('word ', 100) . '</p>');

    signInGuest();
    $tags = metaTags(page\ThreadPage::class, ['id' => $threadID]);
    expectSame(["Topic <1> & more$suffix", 'article'], [$tags['og:title'] ?? null, $tags['og:type'] ?? null], 'A thread has a title and a type');
    expectSame((new Thread($threadID))->getLink(), $tags['og:url'] ?? null, 'A thread has a link');
    $description = $tags['og:description'] ?? '';
    expectSame(true, str_starts_with($description, 'First <b> & "line" Second third'), "The first post describes a thread: $description");
    expectSame(false, str_contains($description, 'Secret'), 'Spoilers stay hidden');
    expectSame($description, $tags['description'] ?? null, 'Search engines get the same description');

    $tags = metaTags(page\ThreadPage::class, ['postID' => $replyID]);
    expectSame((new Post($replyID))->getLink(), $tags['og:url'] ?? null, 'A post has its own link');
    $description = $tags['og:description'] ?? '';
    expectSame([true, true], [str_starts_with($description, 'word word'), mb_strlen($description) <= 255], 'A linked post describes itself');

    // The file belongs to another post, the message shows a placeholder with HTML.
    $setMessage($firstPostID, '<p>Before</p><p><woltlab-metacode data-name="attach" data-attributes="' . base64_encode('[999999]') . '"></woltlab-metacode></p>');
    newRequest();
    $description = metaTags(page\ThreadPage::class, ['id' => $threadID])['og:description'] ?? '';
    expectSame([true, false], [str_starts_with($description, 'Before'), str_contains($description, '<')], "Attachments leave no HTML: $description");

    foreach ([
        [$boardID, 'Preview', 'Plain & simple board'],
        [$htmlID, 'HTML', 'Bold & more'],
        [$metaID, 'Meta', 'For "search" engines'],
        [$emptyID, 'Empty', null],
    ] as [$id, $title, $expected]) {
        $tags = metaTags(page\BoardPage::class, ['id' => $id]);
        expectSame(
            [$title . $suffix, 'website', $expected],
            [$tags['og:title'] ?? null, $tags['og:type'] ?? null, $tags['og:description'] ?? null],
            "Meta tags of the board $title"
        );
        expectSame(BoardCache::getInstance()->getBoard($id)->getLink(), $tags['og:url'] ?? null, "Link of the board $title");
    }

    $tags = metaTags(page\BoardListPage::class, []);
    $title = PageCache::getInstance()->getPageByController(page\BoardListPage::class)->getTitle();
    expectSame([$title . $suffix, 'website', true], [$tags['og:title'] ?? null, $tags['og:type'] ?? null, !empty($tags['og:url'])], 'Meta tags of the board list');

    signIn('dev');
    acl($boardID, 'group', 1, ['canReadThread' => 0]);
    signInGuest();
    expectSame(null, metaTags(page\ThreadPage::class, ['id' => $threadID]), 'Guests get no preview of a hidden thread');
}
