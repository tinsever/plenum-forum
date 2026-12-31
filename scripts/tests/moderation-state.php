<?php

use forum\action\PostCopyDialogAction;
use forum\action\PostMergeDialogAction;
use forum\action\PostMoveDialogAction;
use forum\action\ThreadAnnouncementDialogAction;
use forum\action\ThreadMergeDialogAction;
use forum\action\ThreadMoveDialogAction;
use forum\data\board\Board;
use forum\data\board\BoardAction;
use forum\data\board\BoardCache;
use forum\data\board\BoardEditor;
use forum\data\post\LikeablePost;
use forum\data\post\Post;
use forum\data\post\PostAction;
use forum\data\thread\Thread;
use forum\data\thread\ThreadAction;
use forum\system\board\BoardPermissionHandler;
use forum\system\cache\runtime\PostRuntimeCache;
use forum\system\cache\runtime\ThreadRuntimeCache;
use forum\system\cronjob\ForumCleanUpCronjob;
use forum\system\endpoint\controller\forum\posts;
use forum\system\endpoint\controller\forum\threads;
use forum\system\listView\user\ThreadListView;
use forum\system\thread\ThreadStatusHandler;
use Laminas\Diactoros\ServerRequest;
use wcf\data\cronjob\Cronjob;
use wcf\data\object\type\ObjectTypeCache;
use wcf\data\user\User;
use wcf\system\cache\builder\LabelCacheBuilder;
use wcf\system\html\input\HtmlInputProcessor;
use wcf\system\moderation\queue\ModerationQueueManager;
use wcf\system\reaction\ReactionHandler;
use wcf\system\WCF;

function sqlRows(string $sql, array $parameters = []): array
{
    $statement = WCF::getDB()->prepare($sql);
    $statement->execute($parameters);

    return $statement->fetchAll(PDO::FETCH_NUM);
}

function sqlValue(string $sql, array $parameters = []): mixed
{
    return sqlRows($sql, $parameters)[0][0] ?? null;
}

function modBoard(string $title, array $data = []): int
{
    $boardID = BoardEditor::create(['title' => $title] + $data)->boardID;
    BoardEditor::resetCache();

    return $boardID;
}

function modText(string $message): HtmlInputProcessor
{
    $processor = new HtmlInputProcessor();
    $processor->process("<p>$message</p>", Post::OBJECT_TYPE);

    return $processor;
}

/** @param array<string, int> $permissions */
function acl(int $boardID, string $type, int $holderID, array $permissions): void
{
    // Only an existing handler notices the change within the same request.
    BoardPermissionHandler::getInstance();
    foreach ($permissions as $name => $value) {
        sqlRowsAffected("REPLACE INTO wcf1_acl_option_to_$type (optionID, objectID, {$type}ID, optionValue)
            SELECT optionID, ?, ?, ? FROM wcf1_acl_option WHERE objectTypeID = ? AND optionName = ?", [
            $boardID,
            $holderID,
            $value,
            ObjectTypeCache::getInstance()->getObjectTypeIDByName('com.woltlab.wcf.acl', 'com.tinsever.forum.board'),
            $name,
        ]);
    }
    BoardEditor::resetCache();
}

/** Threads and replies are created like in a form, so that every counter and index exists. */
function modThread(int $boardID, string $topic, string $author, int $age, array $data = [], array $parameters = []): int
{
    $user = User::getUserByUsername($author);

    return (new ThreadAction([], 'create', $parameters + [
        'data' => $data + [
            'boardID' => $boardID,
            'topic' => $topic,
            'time' => TIME_NOW - $age,
            'userID' => $user->userID,
            'username' => $user->username,
            'isDisabled' => 0,
        ],
        'htmlInputProcessor' => modText("$topic message"),
    ]))->executeAction()['returnValues']->threadID;
}

function modReply(int $threadID, string $author, int $age, array $data = [], array $parameters = []): int
{
    $user = User::getUserByUsername($author);

    return (new PostAction([], 'create', $parameters + [
        'data' => $data + [
            'threadID' => $threadID,
            'time' => TIME_NOW - $age,
            'userID' => $user->userID,
            'username' => $user->username,
            'isDisabled' => 0,
        ],
        'htmlInputProcessor' => modText("Reply $age"),
    ]))->executeAction()['returnValues']->postID;
}

function modPoll(string $question): array
{
    return ['pollData' => [
        'question' => $question,
        'endTime' => 0,
        'maxVotes' => 1,
        'isChangeable' => 0,
        'isPublic' => 1,
        'resultsRequireVote' => 0,
        'sortByVotes' => 0,
        'options' => [['optionID' => 0, 'optionValue' => "$question option"]],
    ]];
}

function modAttach(int $postID, string $filename = 'file.txt'): int
{
    sqlRowsAffected('INSERT INTO wcf1_attachment (objectTypeID, objectID, filename) VALUES (?, ?, ?)', [
        ObjectTypeCache::getInstance()->getObjectTypeIDByName('com.woltlab.wcf.attachment.objectType', Post::OBJECT_TYPE),
        $postID,
        $filename,
    ]);
    $attachmentID = WCF::getDB()->getInsertID('wcf1_attachment', 'attachmentID');
    sqlRowsAffected('UPDATE forum1_post SET attachments = attachments + 1 WHERE postID = ?', [$postID]);
    sqlRowsAffected('UPDATE forum1_thread SET attachments = attachments + 1 WHERE threadID = ?', [(new Post($postID))->threadID]);

    return $attachmentID;
}

function sqlRowsAffected(string $sql, array $parameters): int
{
    $statement = WCF::getDB()->prepare($sql);
    $statement->execute($parameters);

    return $statement->getAffectedRows();
}

function modReact(int $postID, string $user): void
{
    $object = new LikeablePost(new Post($postID));
    $object->setObjectType(ReactionHandler::getInstance()->getObjectType('com.tinsever.forum.likeablePost'));
    ReactionHandler::getInstance()->react($object, User::getUserByUsername($user), 1);
}

/** Every request starts without the objects of the previous one. */
function newRequest(): void
{
    foreach ([PostRuntimeCache::getInstance(), ThreadRuntimeCache::getInstance()] as $cache) {
        $cache->removeObjects(array_keys($cache->getCachedObjects()));
    }
}

function dialog(string $class, array $query, array $fields = [], string $method = 'POST'): array
{
    newRequest();
    $body = [];
    foreach ($fields as $name => $value) {
        $body["{$class}_{$name}"] = is_array($value) ? array_map(strval(...), $value) : (string)$value;
    }
    $request = (new ServerRequest([], [], null, $method))->withQueryParams($query)->withParsedBody($body);

    return json_decode((string)(new $class())->handle($request)->getBody(), true);
}

function endpoint(string $class, int $id, array $body = []): array
{
    newRequest();
    $request = (new ServerRequest([], [], null, 'POST'))->withParsedBody($body);

    return json_decode((string)(new $class())($request, ['id' => $id])->getBody(), true);
}

/** Recalculate every counter and look for rows whose post or thread is gone. */
function expectConsistent(string $message): void
{
    $type = static fn(string $definition, string $name): int => ObjectTypeCache::getInstance()
        ->getObjectTypeIDByName("com.woltlab.wcf.$definition", "com.tinsever.forum.$name");
    $visible = 'isDeleted = 0 AND isDisabled = 0';
    $first = 'SELECT postID FROM forum1_post WHERE threadID = thread.threadID ORDER BY time, postID LIMIT 1';
    $last = "SELECT postID FROM forum1_post WHERE threadID = thread.threadID AND $visible ORDER BY time DESC, postID DESC LIMIT 1";
    $queues = "{$type('moderation.activation', 'post')}, {$type('moderation.report', 'post')}";
    $threadQueue = $type('moderation.activation', 'thread');
    $orphan = static fn(string $table, int $typeID): string => "SELECT * FROM $table WHERE objectTypeID = $typeID
        AND objectID NOT IN (SELECT postID FROM forum1_post)";

    $checks = [
        'board counters' => "SELECT boardID, threads, posts FROM forum1_board board WHERE (threads, posts) <> (
                SELECT COUNT(*), COALESCE(SUM(1 + replies), 0) FROM forum1_thread
                WHERE boardID = board.boardID AND $visible AND movedThreadID IS NULL)",
        'last thread of the board' => "SELECT boardID FROM forum1_board board WHERE COALESCE((
                SELECT MAX(lastPostTime) FROM forum1_thread WHERE boardID = board.boardID AND $visible AND movedThreadID IS NULL
            ), 0) <> COALESCE((SELECT lastPostTime FROM forum1_board_last_post JOIN forum1_thread USING (threadID)
                WHERE forum1_board_last_post.boardID = board.boardID AND forum1_board_last_post.languageID = 0), 0)",
        'first and last post' => "SELECT threadID FROM forum1_thread thread WHERE movedThreadID IS NULL
            AND NOT (firstPostID <=> ($first) AND lastPostID <=> COALESCE(($last), ($first)))",
        'thread author and time' => 'SELECT thread.threadID FROM forum1_thread thread JOIN forum1_post f ON f.postID = firstPostID
            JOIN forum1_post l ON l.postID = lastPostID
            WHERE NOT (thread.userID <=> f.userID AND thread.time = f.time AND lastPosterID <=> l.userID AND lastPostTime = l.time)',
        'thread counters' => "SELECT threadID FROM forum1_thread thread WHERE movedThreadID IS NULL AND thread.isDisabled = 0
            AND (replies, attachments, polls, cumulativeLikes) <> (
                SELECT GREATEST(COUNT(*) - 1, 0), COALESCE(SUM(attachments), 0), COUNT(pollID), COALESCE(SUM(cumulativeLikes), 0)
                FROM forum1_post WHERE threadID = thread.threadID AND $visible)",
        'user post counters' => 'SELECT userID, forumPosts FROM wcf1_user u WHERE forumPosts <> (
            SELECT COUNT(*) FROM forum1_post post JOIN forum1_thread thread USING (threadID) JOIN forum1_board board USING (boardID)
            WHERE post.userID = u.userID AND post.isDeleted + post.isDisabled + thread.isDeleted + thread.isDisabled = 0 AND countUserPosts = 1)',
        'activity points' => "SELECT userID, activityPoints FROM wcf1_user_activity_point p
            WHERE objectTypeID = {$type('user.activityPointEvent', 'activityPointEvent.post')} AND (items, activityPoints) <> (
                SELECT COUNT(*), 5 * COUNT(*) FROM forum1_post post JOIN forum1_thread thread USING (threadID)
                WHERE post.userID = p.userID AND post.isDeleted + post.isDisabled + thread.isDeleted + thread.isDisabled = 0)",
        'attachments' => "SELECT postID FROM forum1_post WHERE attachments <> (SELECT COUNT(*) FROM wcf1_attachment
            WHERE objectID = postID AND objectTypeID = {$type('attachment.objectType', 'post')})",
        'lost attachments' => $orphan('wcf1_attachment', $type('attachment.objectType', 'post')),
        'polls' => "SELECT pollID FROM wcf1_poll poll WHERE objectTypeID = {$type('poll', 'post')}
            AND NOT EXISTS (SELECT 1 FROM forum1_post WHERE postID = poll.objectID AND pollID = poll.pollID)",
        'reactions' => $orphan('wcf1_like', $type('like.likeableObject', 'likeablePost')),
        'reaction summaries' => $orphan('wcf1_like_object', $type('like.likeableObject', 'likeablePost')),
        'reaction activity' => $orphan('wcf1_user_activity_event', $type('user.recentActivityEvent', 'likeablePost.recentActivityEvent')),
        'reply activity' => $orphan('wcf1_user_activity_event', $type('user.recentActivityEvent', 'recentActivityEvent.post')),
        'edit history' => $orphan('wcf1_edit_history_entry', $type('edit.historySavingObject', 'post')),
        'post queues' => "SELECT * FROM wcf1_moderation_queue WHERE objectTypeID IN ($queues)
            AND objectID NOT IN (SELECT postID FROM forum1_post)",
        'thread queues' => "SELECT * FROM wcf1_moderation_queue WHERE objectTypeID = $threadQueue
            AND objectID NOT IN (SELECT threadID FROM forum1_thread)",
        'boards of the queues' => "SELECT queueID FROM wcf1_moderation_queue
            LEFT JOIN forum1_post ON objectTypeID IN ($queues) AND postID = objectID
            JOIN forum1_thread thread ON thread.threadID = COALESCE(forum1_post.threadID, objectID)
            WHERE objectTypeID IN ($queues, $threadQueue) AND containerID <> boardID",
        'disabled content without a queue' => "SELECT postID FROM forum1_post post JOIN forum1_thread thread USING (threadID)
            WHERE post.isDisabled = 1 AND NOT EXISTS (SELECT 1 FROM wcf1_moderation_queue WHERE status <> 2 AND (
                objectTypeID = {$type('moderation.activation', 'post')} AND objectID = postID
                OR objectTypeID = $threadQueue AND objectID = threadID AND postID = firstPostID))",
        'search index' => 'SELECT postID, objectID FROM forum1_post post JOIN forum1_thread thread USING (threadID)
            LEFT JOIN forum1_post_search_index i ON objectID = postID
            WHERE objectID IS NULL OR i.subject <> IF(postID = firstPostID, topic, post.subject)',
        'stale search index' => 'SELECT objectID FROM forum1_post_search_index WHERE objectID NOT IN (SELECT postID FROM forum1_post)',
        'labels' => "SELECT threadID FROM forum1_thread WHERE hasLabels <> EXISTS (SELECT 1 FROM wcf1_label_object
            WHERE objectID = threadID AND objectTypeID = {$type('label.object', 'thread')})",
        'lost labels' => "SELECT * FROM wcf1_label_object WHERE objectTypeID = {$type('label.object', 'thread')}
            AND objectID NOT IN (SELECT threadID FROM forum1_thread)",
        'tags' => "SELECT * FROM wcf1_tag_to_object WHERE objectTypeID = {$type('tagging.taggableObject', 'thread')}
            AND objectID NOT IN (SELECT threadID FROM forum1_thread)",
        'thread activity' => "SELECT * FROM wcf1_user_activity_event WHERE objectTypeID = {$type('user.recentActivityEvent', 'recentActivityEvent.thread')}
            AND objectID NOT IN (SELECT threadID FROM forum1_thread)",
        'notifications' => "SELECT * FROM wcf1_user_notification JOIN wcf1_user_notification_event USING (eventID)
            WHERE objectTypeID = {$type('notification.objectType', 'post.notification')}
                AND objectID NOT IN (SELECT postID FROM forum1_post)
            OR objectTypeID = {$type('notification.objectType', 'likeablePost.notification')}
                AND objectID NOT IN (SELECT likeID FROM wcf1_like)",
        'modification log' => "SELECT logID, action FROM wcf1_modification_log
            WHERE objectTypeID = {$type('modifiableContent', 'thread')} AND action <> 'delete' AND objectID NOT IN (SELECT threadID FROM forum1_thread)
            OR objectTypeID = {$type('modifiableContent', 'post')} AND parentObjectID NOT IN (SELECT threadID FROM forum1_thread)",
        'links to a thread in the same board' => 'SELECT link.threadID FROM forum1_thread link
            JOIN forum1_thread thread ON thread.threadID = link.movedThreadID WHERE link.boardID = thread.boardID OR link.topic <> thread.topic',
    ];
    foreach ($checks as $name => $sql) {
        expectSame([], sqlRows($sql), "$message: $name");
    }
}

/** A board with a thread that uses everything a moderator could lose. */
function modFixture(): array
{
    sqlRowsAffected("INSERT INTO wcf1_label_group (groupName) VALUES ('State')", []);
    $groupID = WCF::getDB()->getInsertID('wcf1_label_group', 'groupID');
    sqlRowsAffected("INSERT INTO wcf1_label (groupID, label) VALUES (?, 'Open')", [$groupID]);
    $labelID = WCF::getDB()->getInsertID('wcf1_label', 'labelID');
    LabelCacheBuilder::getInstance()->reset();
    $source = modBoard('Source', ['enableBestAnswer' => 1, 'enableMarkingAsDone' => 1]);
    $target = modBoard('Target', ['countUserPosts' => 0]);
    sqlRowsAffected('INSERT INTO wcf1_label_group_to_object VALUES (?, ?, ?)', [
        $groupID,
        ObjectTypeCache::getInstance()->getObjectTypeIDByName('com.woltlab.wcf.label.objectType', 'com.tinsever.forum.board'),
        $source,
    ]);
    BoardEditor::resetCache();

    // The developer accounts have no notification settings of their own.
    sqlRowsAffected('INSERT IGNORE INTO wcf1_user_notification_event_to_user (userID, eventID)
        SELECT userID, eventID FROM wcf1_user, wcf1_user_notification_event WHERE userID IN (2, 3)', []);

    $threadID = modThread($source, 'Rich', 'alice', 100, [], modPoll('First') + [
        'subscribeThread' => true,
        'tags' => ['moderation'],
        'labelIDs' => [$groupID => $labelID],
    ]);
    $second = modReply($threadID, 'bob', 90, [], ['subscribeThread' => true]);
    $third = modReply($threadID, 'alice', 80);
    (new PostAction([$third], 'update', modPoll('Second')))->executeAction();
    $fourth = modReply($threadID, 'bob', 70);
    foreach ([$second, $fourth] as $postID) {
        modAttach($postID);
        modReact($postID, 'alice');
    }
    expectSame(true, sqlValue('SELECT COUNT(*) FROM wcf1_user_notification') >= 4, 'The fixture sends notifications');
    expectConsistent('Fixture');

    return [$source, $target, $threadID, [(new Thread($threadID))->firstPostID, $second, $third, $fourth]];
}

function checkThreadModeration(): void
{
    signIn('dev');
    [$source, $target, $threadID, $postIDs] = modFixture();
    $thread = static fn(): Thread => new Thread($threadID);
    $logs = static fn(): array => array_column(sqlRows(
        'SELECT action FROM wcf1_modification_log WHERE objectTypeID = ? AND objectID = ? ORDER BY logID',
        [ObjectTypeCache::getInstance()->getObjectTypeIDByName('com.woltlab.wcf.modifiableContent', 'com.tinsever.forum.thread'), $threadID]
    ), 0);

    // Flags and visibility, each through the endpoint the interface uses.
    foreach ([
        [threads\CloseThread::class, 'isClosed', 1], [threads\OpenThread::class, 'isClosed', 0],
        [threads\StickThread::class, 'isSticky', 1], [threads\UnstickThread::class, 'isSticky', 0],
        [threads\MarkThreadAsDone::class, 'isDone', 1], [threads\MarkThreadAsUndone::class, 'isDone', 0],
        [threads\SoftDeleteThread::class, 'isDeleted', 1], [threads\RestoreThread::class, 'isDeleted', 0],
        [threads\DisableThread::class, 'isDisabled', 1], [threads\EnableThread::class, 'isDisabled', 0],
    ] as [$class, $column, $value]) {
        endpoint($class, $threadID);
        expectSame($value, $thread()->{$column}, "$class sets $column");
        expectConsistent($class);
    }
    expectSame(
        ['close', 'open', 'sticky', 'unsticky', 'done', 'undone', 'trash', 'restore', 'disable', 'enable'],
        $logs(),
        'Each change is logged once'
    );
    expectSame(4, $thread()->replies + 1, 'The thread is complete again');

    endpoint(posts\MarkPostAsBestAnswer::class, $postIDs[1]);
    expectSame([$postIDs[1], 1], [$thread()->bestAnswerPostID, $thread()->isDone], 'The best answer marks the thread as done');
    endpoint(posts\UnmarkPostAsBestAnswer::class, $postIDs[1]);
    expectSame(null, $thread()->bestAnswerPostID, 'The best answer is removed again');
    expectSame(['bestAnswer', 'bestAnswer'], array_slice($logs(), -2), 'Both changes of the best answer are logged');

    // An announcement moves with its thread and is never missing from its own board.
    $listed = static function (int $boardID) use ($threadID): array {
        $announced = sqlValue('SELECT COUNT(*) FROM forum1_thread_announcement WHERE threadID = ? AND boardID = ?', [$threadID, $boardID]);

        return [$announced, isset((new ThreadListView($boardID))->getItems()[$threadID])];
    };
    dialog(ThreadAnnouncementDialogAction::class, ['id' => $threadID], ['boardIDs' => [$source]]);
    expectSame([[1, false], [0, false]], [$listed($source), $listed($target)], 'The announcement replaces the list entry');
    ModerationQueueManager::getInstance()->getOutstandingModerationCount();
    $assignments = static fn(): int => sqlValue('SELECT COUNT(*) FROM wcf1_moderation_queue_to_user');
    expectSame(1, $assignments(), 'WSC remembers who may handle the queue of the thread');
    dialog(ThreadMoveDialogAction::class, ['id' => $threadID], ['boardID' => $target]);
    expectSame(0, $assignments(), 'The new board can have other moderators');
    expectSame([[0, false], [1, false]], [$listed($source), $listed($target)], 'A moved announcement is shown in its new board');
    dialog(ThreadAnnouncementDialogAction::class, ['id' => $threadID], ['boardIDs' => [$source]]);
    expectSame([[1, false], [0, true]], [$listed($source), $listed($target)], 'An announcement for other boards stays in the list of its own board');
    endpoint(threads\UnsetThreadAnnouncement::class, $threadID);
    expectSame([[0, false], [0, true]], [$listed($source), $listed($target)], 'The announcement ends');
    expectConsistent('Announcements');
    expectSame(0, $thread()->hasLabels, 'Labels that do not exist in the new board are removed');

    // Move with a link, rename, move back.
    $links = static fn(): array => sqlRows('SELECT boardID, topic, movedThreadID FROM forum1_thread WHERE movedThreadID IS NOT NULL ORDER BY boardID');
    dialog(ThreadMoveDialogAction::class, ['id' => $threadID], ['boardID' => $target, 'leaveLink' => 1]);
    expectSame([], $links(), 'Moving a thread into its own board changes nothing');
    dialog(ThreadMoveDialogAction::class, ['id' => $threadID], ['boardID' => $source, 'leaveLink' => 1, 'linkExpires' => 7]);
    expectSame([[$target, 'Rich', $threadID]], $links(), 'The link stays in the old board');
    expectSame(TIME_NOW + 7 * 86400, sqlValue('SELECT movedTime FROM forum1_thread WHERE movedThreadID = ?', [$threadID]), 'The link expires after 7 days');
    expectConsistent('Move with a link');
    (new ThreadAction([$threadID], 'update', ['data' => ['topic' => 'Renamed']]))->executeAction();
    expectConsistent('Rename a moved thread');
    dialog(ThreadMoveDialogAction::class, ['id' => $threadID], ['boardID' => $target, 'leaveLink' => 1]);
    expectSame([[$source, 'Renamed', $threadID]], $links(), 'Moving the thread back replaces the old link');
    expectConsistent('Move back');
    expectSame([2, 2, 2], [
        sqlValue('SELECT COUNT(*) FROM wcf1_poll'),
        sqlValue('SELECT COUNT(*) FROM wcf1_attachment'),
        sqlValue('SELECT COUNT(*) FROM wcf1_like'),
    ], 'Polls, attachments and reactions survive');

    // Links in other boards follow a merged thread.
    $moved = modThread($target, 'Moved', 'bob', 30);
    dialog(ThreadMoveDialogAction::class, ['id' => $moved], ['boardID' => $source, 'leaveLink' => 1]);

    // Merge across boards, with a link and a disabled thread as the source.
    $other = modThread($source, 'Older', 'bob', 200);
    $pending = modThread($source, 'Pending', 'alice', 60, ['isDisabled' => 1]);
    modReply($pending, 'bob', 50);
    ThreadStatusHandler::saveStatus($other, ThreadStatusHandler::STATUS_WATCHING, true, 1);
    ThreadStatusHandler::saveStatus($threadID, ThreadStatusHandler::STATUS_IGNORING, true, 2);
    // The article itself does not matter here.
    sqlRowsAffected('SET FOREIGN_KEY_CHECKS = 0', []);
    sqlRowsAffected('INSERT INTO forum1_article_thread VALUES (1, ?)', [$threadID]);
    sqlRowsAffected('SET FOREIGN_KEY_CHECKS = 1', []);
    dialog(ThreadMergeDialogAction::class, ['id' => $threadID], ['targetThread' => $threadID]);
    expectSame(3, $thread()->replies, 'A thread cannot be merged into itself');
    (new ThreadAction([$threadID], 'merge', ['targetThreadID' => $threadID]))->executeAction();
    expectSame(3, $thread()->replies, 'The action ignores a merge into itself');
    $response = dialog(ThreadMergeDialogAction::class, ['ids' => [$threadID, $other, $pending, $moved]], ['targetThreadID' => $other]);
    expectSame((new Thread($other))->getLink(), $response['redirectUrl'] ?? null, 'The dialog leads to the target');
    expectSame([0, 0], [$thread()->threadID ?: 0, (new Thread($pending))->threadID ?: 0], 'The sources are gone');
    expectSame([6, 2], [(new Thread($other))->replies, (new Thread($other))->polls], 'The target has all visible posts');
    expectSame([[$target, 'Older', $other]], $links(), 'Only the link in the other board is left and leads to the target');
    expectSame([[1, 'watching'], [3, 'watching']], sqlRows(
        'SELECT userID, status FROM forum1_thread_user_status WHERE threadID = ? ORDER BY userID',
        [$other]
    ), 'The subscriptions are kept');
    expectSame($other, sqlValue('SELECT threadID FROM forum1_article_thread'), 'The article leads to the target');
    expectConsistent('Merge threads');
}

function checkPostModeration(): void
{
    signIn('dev');
    [$source, $target, $threadID, $postIDs] = modFixture();
    [$first, $second, $third, $fourth] = $postIDs;
    $thread = static fn(): Thread => new Thread($threadID);

    foreach ([
        [posts\ClosePost::class, 'isClosed', 1], [posts\OpenPost::class, 'isClosed', 0],
        [posts\SoftDeletePost::class, 'isDeleted', 1], [posts\RestorePost::class, 'isDeleted', 0],
        [posts\DisablePost::class, 'isDisabled', 1], [posts\EnablePost::class, 'isDisabled', 0],
    ] as [$class, $column, $value]) {
        endpoint($class, $fourth);
        expectSame($value, (new Post($fourth))->{$column}, "$class sets $column");
        expectSame($value && $column !== 'isClosed' ? $third : $fourth, $thread()->lastPostID, "$class updates the last post");
        expectConsistent($class);
    }
    // The first post stands for the whole thread.
    endpoint(posts\SoftDeletePost::class, $first);
    expectSame([1, 0], [$thread()->isDeleted, (new Post($first))->isDeleted], 'Deleting the first post trashes the thread');
    endpoint(threads\RestoreThread::class, $threadID);

    // A reply that was never approved must not cost its author any points.
    $pending = modReply($threadID, 'alice', 40, ['isDisabled' => 1]);
    expectConsistent('Reply that needs approval');
    endpoint(posts\DeletePost::class, $pending);
    expectConsistent('Delete a reply that needs approval');

    // Split: the oldest posts leave the thread, among them the first one.
    endpoint(posts\MarkPostAsBestAnswer::class, $second);
    $response = dialog(PostMoveDialogAction::class, ['ids' => [$first, $second]], [
        'target' => 'new',
        'boardID' => $target,
        'topic' => 'Split',
    ]);
    $split = new Thread((new Post($first))->threadID);
    expectSame($split->getLink(), $response['result']['redirectUrl'] ?? null, 'The dialog leads to the new thread');
    expectSame(['Split', $target, 1, 2], [$split->topic, $split->boardID, $split->replies, $split->userID], 'The new thread is complete');
    expectSame([$third, null], [$thread()->firstPostID, $thread()->bestAnswerPostID], 'The next post opens the old thread');
    expectConsistent('Split a thread');

    // Move everything back, the empty thread disappears.
    dialog(PostMoveDialogAction::class, ['ids' => [$first, $second]], ['target' => 'existing', 'threadID' => "https://example.com/forum/thread/$threadID-rich/"]);
    expectSame([0, $first, 3], [(new Thread($split->threadID))->threadID ?: 0, $thread()->firstPostID, $thread()->replies], 'All posts are back');
    expectConsistent('Move all posts');

    // A disabled thread loses its first post and with it the queue entry for that post.
    $disabled = modThread($source, 'Disabled', 'alice', 60, ['isDisabled' => 1]);
    modReply($disabled, 'bob', 50);
    $hidden = (new Thread($disabled))->firstPostID;
    dialog(PostMoveDialogAction::class, ['ids' => [$hidden]], ['target' => 'new', 'boardID' => $target, 'topic' => 'Moved']);
    expectSame(1, (new Post($hidden))->isDisabled, 'The post still needs approval');
    expectConsistent('Move the first post of a disabled thread');

    // Copies do not share anything with the original.
    dialog(PostCopyDialogAction::class, ['ids' => [$first, $second]], ['target' => 'new', 'boardID' => $source, 'topic' => 'Copy']);
    $copy = new Thread(sqlValue("SELECT threadID FROM forum1_thread WHERE topic = 'Copy'"));
    expectSame([1, 0, 0, 0], [$copy->replies, $copy->attachments, $copy->polls, $copy->cumulativeLikes], 'The copy only has the messages');
    expectSame(3, $thread()->replies, 'The original is unchanged');
    expectConsistent('Copy posts');

    // Merge into a later post: attachments, poll and best answer move along.
    endpoint(posts\MarkPostAsBestAnswer::class, $second);
    dialog(PostMergeDialogAction::class, ['ids' => [$second, $fourth, $first]], ['targetPostID' => $fourth]);
    $merged = new Post($fourth);
    expectSame([$third, $fourth, 1], [$thread()->firstPostID, $thread()->lastPostID, $thread()->replies], 'The merged posts are gone');
    expectSame(1, preg_match('/Rich message.*Reply 90.*Reply 70/s', $merged->message), 'The messages are joined in order');
    expectSame([2, true], [$merged->attachments, $merged->pollID !== null], 'The merged post has both attachments and the poll');
    expectSame($fourth, $thread()->bestAnswerPostID, 'The merged post is the best answer');
    expectConsistent('Merge posts');
}

function checkPermanentDeletion(): void
{
    signIn('dev');
    [$source, $target, $threadID, $postIDs] = modFixture();
    $gone = static fn(int $id): bool => !(new Thread($id))->threadID;

    // The action removes just the first post, unlike the endpoint.
    (new PostAction([$postIDs[0]], 'delete'))->executeAction();
    expectSame([$postIDs[1], 3], [(new Thread($threadID))->firstPostID, (new Thread($threadID))->userID], 'The second post opens the thread');
    expectConsistent('Delete the first post');

    // A link disappears with its thread, also in another board.
    dialog(ThreadMoveDialogAction::class, ['id' => $threadID], ['boardID' => $target, 'leaveLink' => 1]);
    $link = sqlValue('SELECT threadID FROM forum1_thread WHERE movedThreadID = ?', [$threadID]);
    endpoint(posts\DeletePost::class, (new Thread($threadID))->firstPostID);
    expectSame([true, true], [$gone($threadID), $gone($link)], 'Deleting the first post deletes the thread and its link');
    expectSame(0, sqlValue('SELECT COUNT(*) FROM forum1_post'), 'No post is left');
    expectConsistent('Delete a thread');

    // The cronjob only removes expired links and content that is old enough.
    $keep = modThread($source, 'Keep', 'alice', 300);
    $reply = modReply($keep, 'bob', 290);
    $recent = modReply($keep, 'bob', 280);
    $trashed = modThread($source, 'Trashed', 'bob', 300);
    endpoint(posts\SoftDeletePost::class, $reply);
    endpoint(posts\SoftDeletePost::class, $recent);
    endpoint(threads\SoftDeleteThread::class, $trashed);
    dialog(ThreadMoveDialogAction::class, ['id' => $keep], ['boardID' => $target, 'leaveLink' => 1, 'linkExpires' => 1]);
    $link = sqlValue('SELECT threadID FROM forum1_thread WHERE movedThreadID = ?', [$keep]);
    $old = TIME_NOW - FORUM_TRASH_LIFETIME * 86400 - 1;
    sqlRowsAffected('UPDATE forum1_post SET deleteTime = ? WHERE postID = ?', [$old, $reply]);
    (new ForumCleanUpCronjob())->execute(new Cronjob(null, []));
    expectSame([false, false, false], [$gone($keep), $gone($trashed), $gone($link)], 'Recent threads and links stay');
    expectSame([0, $recent], [(new Post($reply))->postID ?: 0, (new Post($recent))->postID], 'Only the old reply is removed');
    sqlRowsAffected('UPDATE forum1_thread SET deleteTime = ? WHERE threadID = ?', [$old, $trashed]);
    sqlRowsAffected('UPDATE forum1_thread SET movedTime = ? WHERE threadID = ?', [TIME_NOW - 1, $link]);
    (new ForumCleanUpCronjob())->execute(new Cronjob(null, []));
    expectSame([false, true, true], [$gone($keep), $gone($trashed), $gone($link)], 'The expired link and thread are removed, not the target');
    expectConsistent('Empty the trash');

    // Deleting a category takes the boards below and the links to them along.
    $category = modBoard('Category', ['boardType' => Board::TYPE_CATEGORY]);
    $board = modBoard('Child', ['parentID' => $category]);
    $child = modBoard('Grandchild', ['parentID' => $board]);
    $lost = modThread($source, 'Lost', 'alice', 20);
    modAttach(modReply($lost, 'bob', 10, [], modPoll('Lost')));
    dialog(ThreadMoveDialogAction::class, ['id' => $lost], ['boardID' => $child, 'leaveLink' => 1]);
    $linked = modThread($child, 'Linked', 'bob', 30);
    dialog(ThreadMoveDialogAction::class, ['id' => $linked], ['boardID' => $source, 'leaveLink' => 1]);
    modThread($board, 'Waiting', 'alice', 15, ['isDisabled' => 1]);
    acl($child, 'user', 2, ['canReadThread' => 1]);
    expectConsistent('Before deleting a category');
    (new BoardAction([$category], 'delete'))->executeAction();
    expectSame([null, null, null], array_map(BoardCache::getInstance()->getBoard(...), [$category, $board, $child]), 'All boards are gone');
    expectSame([true, false], [$gone($lost), $gone($linked)], 'Only the thread that was moved away survives');
    expectSame(0, sqlValue('SELECT COUNT(*) FROM forum1_thread WHERE movedThreadID IS NOT NULL'), 'No link is left');
    expectSame(0, sqlValue('SELECT COUNT(*) FROM wcf1_acl_option_to_user WHERE objectID = ?', [$child]), 'The permissions are gone');
    expectConsistent('Delete a category');
}
