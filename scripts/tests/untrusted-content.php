<?php

use forum\action\ThreadEditDialogAction;
use forum\data\board\BoardEditor;
use forum\data\post\Post;
use forum\data\post\PostAction;
use forum\data\rss\feed\RssFeedEditor;
use forum\data\thread\Thread;
use forum\system\label\object\ThreadLabelObjectHandler;
use forum\system\rss\RssFeedImporter;
use forum\system\rss\RssFeedReader;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Uri;
use wcf\data\moderation\queue\ModerationQueue;
use wcf\data\poll\PollAction;
use wcf\data\user\group\UserGroup;
use wcf\data\user\User;
use wcf\data\user\UserAction;
use wcf\system\acl\ACLHandler;
use wcf\system\cache\builder\LabelCacheBuilder;
use wcf\system\cache\builder\UserGroupCacheBuilder;
use wcf\system\cache\builder\UserGroupPermissionCacheBuilder;
use wcf\system\endpoint\controller\accountSwitcher\SwitchAccount;
use wcf\system\moderation\queue\ModerationQueueActivationManager;
use wcf\system\moderation\queue\ModerationQueueReportManager;
use wcf\system\user\LinkedAccountHandler;
use wcf\system\user\storage\UserStorageHandler;
use wcf\system\WCF;

require_once __DIR__ . '/permissions.php';

/** Content from feeds and imports must never reach the page as active HTML. */
function checkUntrustedContent(): void
{
    $boardID = modBoard('Untrusted');
    $script = '<script>alert(1)</script>';
    $encoded = htmlspecialchars($script);
    $contents = ["[html]{$encoded}[/html]", "<pre class=\"woltlabHtml\">{$encoded}</pre>", $script];
    $items = '';
    foreach ($contents as $key => $content) {
        $items .= "<item><title>Entry $key</title><guid>$key</guid><description>" . htmlspecialchars($content) . '</description></item>';
    }
    $file = $GLOBALS['core'] . '/untrusted-fixture.xml';
    file_put_contents($file, "<?xml version=\"1.0\"?><rss version=\"2.0\"><channel>{$items}</channel></rss>");
    try {
        $feed = RssFeedEditor::create([
            'boardID' => $boardID,
            'url' => 'http://localhost/' . basename($GLOBALS['core']) . '/untrusted-fixture.xml',
            'searchKeywords' => '',
            'threadTags' => '',
        ]);
        expectSame(count($contents), (new RssFeedImporter())->import($feed), 'The feed is imported');
    } finally {
        unlink($file);
    }
    $rows = sqlRows('SELECT firstPostID FROM forum1_thread WHERE boardID = ?', [$boardID]);
    foreach ($rows as [$postID]) {
        $post = new Post($postID);
        expectSame(false, stripos($post->getFormattedMessage() . $post->getSimplifiedFormattedMessage(), '<script>alert') !== false, "Feed entry in post $postID has no script");
    }

    $redirect = (new ReflectionMethod(RssFeedReader::class, 'checkRedirect'))->getClosure();
    foreach (['http://127.0.0.1/' => false, 'http://[::1]/' => false, 'http://10.0.0.1/' => false, 'http://localhost/' => false, 'http://93.184.216.34/' => true, 'https://feed.test/' => true] as $url => $expected) {
        try {
            $redirect(new Request('GET', 'http://feed.test/'), new Response(302), new Uri($url));
            $allowed = true;
        } catch (Exception) {
            $allowed = false;
        }
        expectSame($expected, $allowed, "Redirect of a feed to $url");
    }

    // Imported BBCode is displayed as text until the rebuild and becomes HTML with the first change.
    $threadID = modThread($boardID, 'Imported', 'alice', 100);
    $postID = modReply($threadID, 'alice', 90);
    $otherID = modReply($threadID, 'alice', 80);
    $legacy = static fn() => sqlRowsAffected('UPDATE forum1_post SET message = ?, enableHtml = 0 WHERE postID = ?', ["$script\nText", $postID]);
    $safe = static function (string $case) use ($postID): void {
        $post = new Post($postID);
        expectSame([false, true], [
            stripos($post->getFormattedMessage() . $post->getSimplifiedFormattedMessage(), '<script>alert') !== false,
            str_contains($post->getPlainTextMessage(), 'Text'),
        ], "Imported post is safe: $case");
    };
    $legacy();
    $safe('before the rebuild');
    newRequest();
    (new PostAction([$postID, $otherID], 'merge', ['targetPostID' => $postID]))->executeAction();
    $safe('after merging');
    expectSame(1, (new Post($postID))->enableHtml, 'A changed post contains HTML');
    $legacy();
    (new PostAction([$postID], 'update', ['isEdit' => true, 'htmlInputProcessor' => modText('New')]))->executeAction();
    $old = sqlValue('SELECT message FROM wcf1_edit_history_entry WHERE objectID = ? ORDER BY entryID DESC LIMIT 1', [$postID]);
    expectSame(false, stripos((string)$old, '<script>alert') !== false, 'The edit history stores imported posts as safe HTML');
}

/** Rights that apply outside of the pages of the forum. */
function checkIndirectPermissions(): void
{
    signIn('dev');
    $boardID = modBoard('Rights');
    $threadID = modThread($boardID, 'Topic', 'dev', 100);
    $firstPostID = (new Thread($threadID))->firstPostID;
    $postID = modReply($threadID, 'dev', 90, [], modPoll('Public'));
    $pollID = (new Post($postID))->pollID;

    foreach (['readable' => 1, 'hidden' => 0] as $case => $value) {
        setModeratorPermissions(2, [$boardID => ['canReadThread' => $value]]);
        signIn('alice');
        $voters = attempt(static function () use ($pollID) {
            $action = new PollAction([], 'getGroupedUserList', ['pollID' => $pollID]);
            $action->validateAction();

            return true;
        });
        expectSame($value ? true : null, $voters, "Voters of a poll in a $case board");
    }

    // Removing content through the queue needs the same right as in the forum.
    sqlRowsAffected("REPLACE INTO wcf1_user_group_option_value (groupID, optionID, optionValue)
        SELECT groupID, optionID, '1' FROM wcf1_user_group, wcf1_user_group_option
        WHERE groupType = 3 AND optionName = 'mod.general.canUseModeration'", []);
    UserGroupPermissionCacheBuilder::getInstance()->reset();
    $queue = static fn(): int => sqlValue('SELECT MAX(queueID) FROM wcf1_moderation_queue');
    $rights = ['canEditPost' => 1, 'canEnablePost' => 1, 'canEnableThread' => 1, 'canDeletePost' => 1];
    $canRemove = static function (int $queueID, string $handler, array $permissions) use ($boardID, $rights): bool {
        setModeratorPermissions(3, [$boardID => $permissions + $rights]);
        signIn('bob');
        newRequest();

        return (new $handler())->canRemoveContent(new ModerationQueue($queueID));
    };
    $n = 'forum\\system\\moderation\\queue\\';
    signIn('dev');
    ModerationQueueReportManager::getInstance()->addReport(Post::OBJECT_TYPE, $firstPostID, 'Report');
    $reportID = $queue();
    (new PostAction([$postID], 'disable'))->executeAction();
    $disabledID = $queue();
    $hiddenID = modThread($boardID, 'Hidden', 'dev', 50, ['isDisabled' => 1]);
    ModerationQueueActivationManager::getInstance()->addModeratedContent('com.tinsever.forum.thread', $hiddenID);
    $threadQueueID = $queue();
    foreach ([
        'report of a first post' => [$reportID, "{$n}report\\PostModerationQueueReportHandler", 'canDeleteThread'],
        'disabled post' => [$disabledID, "{$n}activation\\PostModerationQueueActivationHandler", 'canDeletePostCompletely'],
        'disabled thread' => [$threadQueueID, "{$n}activation\\ThreadModerationQueueActivationHandler", 'canDeleteThreadCompletely'],
    ] as $case => [$queueID, $handler, $permission]) {
        expectSame([true, false], [
            $canRemove($queueID, $handler, [$permission => 1]),
            $canRemove($queueID, $handler, [$permission => 0]),
        ], "Removing a $case needs $permission");
    }

    // An author keeps the labels of moderators.
    sqlRowsAffected("INSERT INTO wcf1_label_group (groupName) VALUES ('Team')", []);
    $groupID = WCF::getDB()->getInsertID('wcf1_label_group', 'groupID');
    sqlRowsAffected("INSERT INTO wcf1_label (groupID, label) VALUES (?, 'Checked')", [$groupID]);
    $labelID = WCF::getDB()->getInsertID('wcf1_label', 'labelID');
    $acl = ACLHandler::getInstance();
    sqlRowsAffected('INSERT INTO wcf1_label_group_to_object SELECT ?, objectTypeID, ? FROM wcf1_object_type WHERE objectType = ? AND definitionID = (SELECT definitionID FROM wcf1_object_type_definition WHERE definitionName = ?)', [$groupID, $boardID, 'com.tinsever.forum.board', 'com.woltlab.wcf.label.objectType']);
    sqlRowsAffected('INSERT INTO wcf1_acl_option_to_user (optionID, objectID, userID, optionValue) SELECT optionID, ?, 1, 1 FROM wcf1_acl_option WHERE objectTypeID = ? AND optionName = ?', [$groupID, $acl->getObjectTypeID('com.woltlab.wcf.label'), 'canSetLabel']);
    LabelCacheBuilder::getInstance()->reset();
    BoardEditor::resetCache();
    $own = modThread($boardID, 'Own', 'alice', 40);
    ThreadLabelObjectHandler::getInstance()->setBoardID($boardID);
    ThreadLabelObjectHandler::getInstance()->setLabels([$labelID], $own, false);
    sqlRowsAffected('UPDATE forum1_thread SET hasLabels = 1 WHERE threadID = ?', [$own]);
    setModeratorPermissions(2, [$boardID => ['canReadThread' => 1]]);
    signIn('alice');
    dialog(ThreadEditDialogAction::class, ['id' => $own], ['topic' => 'Own changed']);
    expectSame(['Own changed', 1], [(new Thread($own))->topic, (new Thread($own))->hasLabels], 'The author changes the topic');
    expectSame(1, (int)sqlValue('SELECT COUNT(*) FROM wcf1_label_object WHERE objectID = ? AND labelID = ?', [$own, $labelID]), 'The label of a moderator is kept');
}

function checkLinkedAccountAccess(): void
{
    $handler = LinkedAccountHandler::getInstance();
    $alice = WCF::getUser();
    $bob = User::getUserByUsername('bob');
    $handler->link($alice, $bob);
    expectSame(null, $handler->getSwitchError($bob), 'A linked account is available');

    sqlRowsAffected("INSERT INTO wcf1_user_group (groupName, groupType) VALUES ('Locked', 4)", []);
    $locked = WCF::getDB()->getInsertID('wcf1_user_group', 'groupID');
    sqlRowsAffected("INSERT INTO wcf1_user_group_option_value (groupID, optionID, optionValue) SELECT ?, optionID, '-1' FROM wcf1_user_group_option WHERE optionName = 'user.profile.canSwitchAccounts'", [$locked]);
    sqlRowsAffected('INSERT INTO wcf1_user_to_group (userID, groupID) VALUES (?, ?)', [$bob->userID, $locked]);
    UserGroupCacheBuilder::getInstance()->reset();
    (new ReflectionProperty(UserGroup::class, 'cache'))->setValue(null, UserGroupCacheBuilder::getInstance()->rebuild([]));
    UserGroupPermissionCacheBuilder::getInstance()->reset();
    UserStorageHandler::getInstance()->reset([$bob->userID], 'groupIDs');
    expectSame('notPermitted', $handler->getSwitchError(new User($bob->userID)), 'A revoked permission closes existing links');
    $response = endpoint(SwitchAccount::class, $bob->userID);
    expectSame(['notPermitted', true], [$response['code'] ?? null, ($response['message'] ?? '') !== ''], 'The reason is part of the response');
    expectSame($alice->userID, WCF::getUser()->userID, 'The active user stays the same');

    (new UserAction([$bob->userID], 'update', ['data' => ['email' => 'bob2@example.test']]))->executeAction();
    expectSame(true, $handler->isLinked($alice->userID, $bob->userID), 'Other changes keep the link');
    (new UserAction([$bob->userID], 'update', ['data' => ['password' => 'new-password']]))->executeAction();
    expectSame(false, $handler->isLinked($alice->userID, $bob->userID), 'A new password removes the links');
}
