<?php

use forum\action\PostCopyDialogAction;
use forum\action\PostMergeDialogAction;
use forum\action\PostMoveDialogAction;
use forum\action\ThreadAddBoardSelectDialogAction;
use forum\action\ThreadAnnouncementDialogAction;
use forum\action\ThreadEditDialogAction;
use forum\action\ThreadMergeDialogAction;
use forum\action\ThreadMoveDialogAction;
use forum\data\board\BoardCache;
use forum\data\board\BoardEditor;
use forum\data\post\Post;
use forum\data\post\PostAction;
use forum\data\thread\Thread;
use forum\form\PostEditForm;
use forum\form\ThreadAddForm;
use forum\page;
use forum\system\board\BoardPermissionHandler;
use forum\system\endpoint\controller\forum\boards;
use forum\system\endpoint\controller\forum\posts;
use forum\system\endpoint\controller\forum\threads;
use forum\system\interaction\user\PostInteractions;
use forum\system\interaction\user\ThreadInteractions;
use forum\system\listView\user\DeletedPostListView;
use forum\system\listView\user\TaggedThreadListView;
use forum\system\listView\user\ThreadListView;
use forum\system\listView\user\UserPostListView;
use forum\system\thread\ThreadStatusHandler;
use Laminas\Diactoros\ServerRequest;
use wcf\data\article\Article;
use wcf\data\article\content\ArticleContent;
use wcf\data\attachment\Attachment;
use wcf\data\box\Box;
use wcf\data\edit\history\entry\EditHistoryEntryAction;
use wcf\data\moderation\queue\ViewableModerationQueueList;
use wcf\data\object\type\ObjectTypeCache;
use wcf\data\page\PageCache;
use wcf\data\poll\PollAction;
use wcf\data\reaction\ReactionAction;
use wcf\data\user\activity\event\ViewableUserActivityEventList;
use wcf\data\user\online\UserOnline;
use wcf\data\user\User;
use wcf\form\IForm;
use wcf\page\EditHistoryPage;
use wcf\system\box\BoxHandler;
use wcf\system\breadcrumb\Breadcrumbs;
use wcf\system\endpoint\controller\core\interactions\GetContextMenuOptions;
use wcf\system\endpoint\controller\core\messages\RenderQuote;
use wcf\system\exception\IllegalLinkException;
use wcf\system\exception\NamedUserException;
use wcf\system\exception\PermissionDeniedException;
use wcf\system\exception\UserInputException;
use wcf\system\MetaTagHandler;
use wcf\system\moderation\queue\ModerationQueueManager;
use wcf\system\moderation\queue\ModerationQueueReportManager;
use wcf\system\page\PageLocationManager;
use wcf\system\request\Request;
use wcf\system\request\RequestHandler;
use wcf\system\search\SearchHandler;
use wcf\system\search\SearchResultHandler;
use wcf\system\SingletonFactory;
use wcf\system\user\notification\UserNotificationHandler;
use wcf\system\WCF;

require_once __DIR__ . '/moderation-state.php';

function signInGuest(): void
{
    WCF::getSession()->changeUser(new User(null), true);
}

/** Returns the response, or null if the request is refused. */
function attempt(Closure $request): mixed
{
    newRequest();
    $level = ob_get_level();
    try {
        return $request();
    } catch (PermissionDeniedException | IllegalLinkException | NamedUserException | UserInputException) {
        return null;
    } finally {
        while (ob_get_level() > $level) {
            ob_end_clean();
        }
    }
}

function renderPage(string $class, array $parameters): string
{
    $_GET = $_REQUEST = $parameters;
    // WSC does not redirect to the canonical URL if there is a request body.
    $_POST = is_subclass_of($class, IForm::class) || $class === EditHistoryPage::class ? [] : ['page' => $class];
    // These keep the content of the previous page.
    (static function () {
        unset(
            self::$__singletonObjects[BoxHandler::class],
            self::$__singletonObjects[PageLocationManager::class],
        );
    })->bindTo(null, SingletonFactory::class)();
    (function () {
        unset($this->items);
    })->bindTo(Breadcrumbs::getInstance(), Breadcrumbs::class)();
    // The templates append to the head of the previous page.
    WCF::getTPL()->clearAssign(['headContent']);
    // The core keeps a reference to this instance.
    (function () {
        $this->objects = $this->indexToObject = [];
        $this->init();
    })->bindTo(MetaTagHandler::getInstance(), MetaTagHandler::class)();
    // The templates ask for the active page.
    (function () use ($class) {
        $this->activeRequest = new Request($class, [], false);
        unset($this->activePage);
    })->bindTo(RequestHandler::getInstance(), RequestHandler::class)();
    ob_start();
    $page = new $class();
    $page->__run();

    return ob_get_clean();
}

function get(string $class, array $query, int $id = 0): string
{
    $request = (new ServerRequest([], [], null, 'GET'))->withQueryParams($query);

    return (string)(new $class())($request, ['id' => $id])->getBody();
}

function box(string $controller, string $position): string
{
    $box = new Box(null, ['boxID' => 1, 'position' => $position, 'additionalData' => serialize(['limit' => 20])]);
    $objectType = ObjectTypeCache::getInstance()->getObjectTypeByName('com.woltlab.wcf.boxController', $controller);
    $controller = new ($objectType->className)();
    $controller->setBox($box);

    return (string)$controller->getContent();
}

function checkPermissionResolution(): void
{
    signIn('dev');
    $parent = modBoard('Parent');
    $child = modBoard('Child', ['parentID' => $parent]);
    $can = static fn(int $boardID, string $permission = 'canReadThread'): bool => BoardCache::getInstance()
        ->getBoard($boardID)->getPermission($permission, User::getUserByUsername('alice'));
    $clear = static function (): void {
        sqlRowsAffected('DELETE FROM wcf1_acl_option_to_user', []);
        sqlRowsAffected('DELETE FROM wcf1_acl_option_to_group', []);
    };

    expectSame([true, true], [$can($parent), $can($child)], 'The group permissions apply without an ACL');
    acl($parent, 'group', 1, ['canReadThread' => 0]);
    expectSame([false, false], [$can($parent), $can($child)], 'A board inherits from its parent');
    acl($parent, 'group', 3, ['canReadThread' => 1]);
    expectSame([true, true], [$can($parent), $can($child)], 'One granting group is sufficient');
    acl($parent, 'user', 2, ['canReadThread' => 0]);
    expectSame([false, false], [$can($parent), $can($child)], 'The user wins over the groups');
    acl($child, 'group', 3, ['canReadThread' => 1]);
    expectSame([false, true], [$can($parent), $can($child)], 'The board wins over an inherited user permission');
    acl($child, 'user', 2, ['canReadThread' => 0]);
    expectSame(false, $can($child), 'The user wins in the child board, too');

    $clear();
    acl($parent, 'user', 2, ['canMoveThread' => 1]);
    expectSame([true, true], [$can($parent, 'canMoveThread'), $can($child, 'canMoveThread')], 'A moderator is inherited');
    acl($child, 'user', 2, ['canEnterBoard' => 0]);
    expectSame([true, false], [$can($parent, 'canMoveThread'), $can($child, 'canMoveThread')], 'Nobody moderates what they cannot read');
    $grandchild = modBoard('Grandchild', ['parentID' => $child]);
    acl($grandchild, 'user', 2, ['canEnterBoard' => 1]);
    expectSame(true, $can($grandchild, 'canMoveThread'), 'The permission still applies below that board');
    $clear();
    BoardPermissionHandler::resetCache();
}

/** Every way to reach the content of a board, thread or post. */
function forumPaths(int $boardID, int $threadID, int $postID, int $openThreadID): array
{
    $type = static fn(string $definition, string $name): int => ObjectTypeCache::getInstance()
        ->getObjectTypeIDByName("com.woltlab.wcf.$definition", $name);
    $post = new Post($postID);
    $authorID = $post->userID;
    $tagID = sqlValue('SELECT tagID FROM wcf1_tag_to_object WHERE objectID = ? AND objectTypeID = ?', [$threadID, $type('tagging.taggableObject', 'com.tinsever.forum.thread')]);
    $attachmentID = sqlValue('SELECT attachmentID FROM wcf1_attachment WHERE objectID = ?', [$postID]);
    $list = static fn(object $view): string => $view->isAccessible() ? $view->render() : '';
    $interactions = static fn(string $provider, int $id): string => get(GetContextMenuOptions::class, ['provider' => $provider, 'objectID' => $id]);

    $paths = [
        'board list' => static fn() => renderPage(page\BoardListPage::class, []),
        'board page' => static fn() => renderPage(page\BoardPage::class, ['id' => $boardID]),
        'board page of the link' => static fn() => renderPage(page\BoardPage::class, ['id' => (new Thread($openThreadID))->boardID]),
        'thread page' => static fn() => renderPage(page\ThreadPage::class, ['id' => $threadID]),
        'thread page by post' => static fn() => renderPage(page\ThreadPage::class, ['postID' => $postID]),
        'thread page in another board' => static fn() => renderPage(page\ThreadPage::class, ['id' => $openThreadID]),
        'thread log' => static fn() => renderPage(page\ThreadLogPage::class, ['id' => $threadID]),
        'thread form' => static fn() => renderPage(ThreadAddForm::class, ['id' => $boardID]),
        'boards for a new thread' => static fn() => json_encode(dialog(ThreadAddBoardSelectDialogAction::class, [], [], 'GET')),
        'edit form' => static fn() => renderPage(PostEditForm::class, ['id' => $postID]),
        'edit history' => static fn() => renderPage(EditHistoryPage::class, ['objectType' => 'com.tinsever.forum.post', 'objectID' => $postID]),
        'board feed' => static fn() => renderPage(page\ThreadFeedPage::class, ['id' => $boardID]),
        'thread feed' => static fn() => renderPage(page\ThreadFeedPage::class, ['threadID' => $threadID]),
        'global feed' => static fn() => renderPage(page\ThreadFeedPage::class, []),
        'tagged threads' => static fn() => $list(new TaggedThreadListView([$tagID])),
        'posts of a user' => static fn() => $list(new UserPostListView($authorID)),
        'threads of a user' => static fn() => $list(new ThreadListView(0, 'user', $authorID)),
        'threads of the board' => static fn() => $list(new ThreadListView($boardID)),
        'thread popover' => static fn() => get(threads\GetThreadPopover::class, [], $threadID),
        'post popover' => static fn() => get(posts\GetPostPopover::class, [], $postID),
        'thread header' => static fn() => get(threads\GetThreadContentHeaderTitle::class, [], $threadID),
        'thread interactions' => static fn() => $interactions(ThreadInteractions::class, $threadID),
        'post interactions' => static fn() => $interactions(PostInteractions::class, $postID),
        'quote' => static fn() => get(RenderQuote::class, ['objectType' => 'com.tinsever.forum.post', 'objectID' => $postID, 'isFullQuote' => 'true']),
        'attachment' => static fn() => (new Attachment($attachmentID))->canDownload() ? 'Secret reply' : '',
        'attachment preview' => static fn() => (new Attachment($attachmentID))->canViewPreview() ? 'Secret reply' : '',
        'inline editor' => static function () use ($threadID, $postID) {
            $action = new PostAction([], 'beginEdit', ['objectID' => $postID, 'containerID' => $threadID]);
            $action->validateAction();

            return json_encode($action->executeAction());
        },
        'reactions' => static function () use ($postID) {
            $action = new ReactionAction([], 'getReactionDetails', ['data' => ['objectID' => $postID, 'objectType' => 'com.tinsever.forum.likeablePost']]);
            $action->validateAction();

            return $action->executeAction() ? 'Secret reply' : '';
        },
        'poll result' => static function () use ($post) {
            $action = new PollAction([$post->pollID], 'getResultTemplate');
            $action->validateAction();

            return json_encode($action->executeAction());
        },
        'search' => static function () {
            $search = (new SearchHandler(['q' => '', 'usernames' => 'dev', 'type' => 'com.tinsever.forum.post', 'sortField' => 'time', 'sortOrder' => 'DESC']))->search();

            if ($search === null) {
                return '';
            }
            $results = new SearchResultHandler($search);
            $results->loadSearchResults();

            return implode(array_map(static fn($post) => $post->getSubject() . $post->getFormattedMessage(), $results->getSearchResults()));
        },
        'sitemap' => static function () {
            $objectType = ObjectTypeCache::getInstance()->getObjectTypeByName('com.woltlab.wcf.sitemap.object', 'com.tinsever.forum.thread')->getProcessor();
            $objects = $objectType->getObjectList();
            $objects->readObjects();

            return implode(array_map(static fn(Thread $thread) => $objectType->canView($thread) ? $thread->topic : '', $objects->getObjects()));
        },
        'recent activity' => static function () {
            $events = new ViewableUserActivityEventList();
            $events->readObjects();
            $events->validateEvents();

            return implode(array_map(static fn($event) => $event->getTitle() . $event->getDescription(), $events->getObjects()));
        },
        'online location' => static fn() => PageCache::getInstance()->getPageByIdentifier('com.tinsever.forum.Thread')->getHandler()->getOnlineLocation(
            PageCache::getInstance()->getPageByIdentifier('com.tinsever.forum.Thread'),
            new UserOnline(new User(null, ['pageObjectID' => $threadID]))
        ),
        'page search' => static fn() => json_encode(PageCache::getInstance()->getPageByIdentifier('com.tinsever.forum.Board')->getHandler()->lookup('vault')),
        'article discussion' => static function () use ($threadID) {
            $article = new Article(null, ['articleID' => 1, 'enableComments' => 1, 'publicationStatus' => 1, 'isDeleted' => 0]);
            $provider = new forum\system\article\discussion\ForumThreadArticleDiscussionProvider($article);
            $provider->setArticleContent(new ArticleContent(null, ['articleContentID' => 1, 'articleID' => 1, 'title' => 'x', 'languageID' => null]));

            return $provider->renderDiscussions();
        },
    ];
    foreach (['', 'unanswered', 'undone', 'latest', 'hot', 'deleted', 'watched', 'participated', 'unread'] as $filter) {
        $paths["$filter threads"] = static fn() => $list(new ThreadListView(0, $filter));
    }
    foreach (['threadList', 'hotThreadList', 'boardList'] as $controller) {
        foreach (['sidebarLeft', 'contentTop'] as $position) {
            $paths["box $controller $position"] = static fn() => box("com.tinsever.forum.$controller", $position);
        }
    }
    $paths['deleted posts'] = static fn() => $list(new DeletedPostListView());
    $paths['notifications'] = static fn() => implode(array_map(
        static fn(array $notification) => $notification['event']->getTitle() . $notification['event']->getMessage(),
        WCF::getUser()->userID ? UserNotificationHandler::getInstance()->getNotifications(50, 0)['notifications'] : []
    ));
    $paths['moderation queue'] = static function () {
        if (!WCF::getUser()->userID) {
            return '';
        }
        ModerationQueueManager::getInstance()->getOutstandingModerationCount();
        $queues = new ViewableModerationQueueList();
        $queues->readObjects();

        return implode(array_map(static fn($queue) => $queue->getTitle(), $queues->getObjects()));
    };

    return $paths;
}

/** @return string[] the paths that reveal the secret */
function leaks(array $paths, string $secret = 'secret|vault'): array
{
    return array_keys(array_filter(
        $paths,
        static fn(Closure $path): bool => (bool)preg_match("~$secret~i", (string)attempt($path))
    ));
}

/** @return array{int, int, int, Closure} hidden board, thread, post, paths */
function hiddenFixture(): array
{
    signIn('dev');
    sqlRowsAffected('INSERT IGNORE INTO wcf1_user_notification_event_to_user (userID, eventID)
        SELECT userID, eventID FROM wcf1_user, wcf1_user_notification_event WHERE userID IN (2, 3)', []);
    sqlRowsAffected('UPDATE wcf1_user SET registrationDate = ?', [TIME_NOW - 86400]);
    $open = modBoard('Open', ['enableMarkingAsDone' => 1]);
    $hidden = modBoard('Vault', ['enableMarkingAsDone' => 1]);
    $openThread = modThread($open, 'Public', 'dev', 200);
    $threadID = modThread($open, 'Secret topic', 'dev', 100, [], ['tags' => ['shared']]);
    dialog(ThreadMoveDialogAction::class, ['id' => $threadID], ['boardID' => $hidden, 'leaveLink' => 1]);
    modThread($hidden, 'Secret topic without a reply', 'dev', 95);
    endpoint(threads\SoftDeleteThread::class, modThread($hidden, 'Secret trash', 'dev', 95));

    // Alice and Bob follow the thread, so that they have notifications about it.
    foreach (['alice' => 2, 'bob' => 3] as $name => $userID) {
        ThreadStatusHandler::saveStatus($threadID, ThreadStatusHandler::STATUS_WATCHING, true, $userID);
        modReply($threadID, $name, 90);
    }
    $postID = modReply($threadID, 'dev', 80, [], modPoll('Secret reply poll') + ['htmlInputProcessor' => modText('Secret reply')]);
    modAttach($postID, 'secret.txt');
    modReact($postID, 'alice');
    (new PostAction([$postID], 'update', ['isEdit' => 1, 'htmlInputProcessor' => modText('Secret reply, edited')]))->executeAction();
    ModerationQueueReportManager::getInstance()->addReport(Post::OBJECT_TYPE, $postID, 'Reason', []);
    modReply($threadID, 'dev', 70, ['isDeleted' => 1, 'deleteTime' => TIME_NOW]);
    sqlRowsAffected('SET FOREIGN_KEY_CHECKS = 0', []);
    sqlRowsAffected('INSERT INTO forum1_article_thread VALUES (1, ?)', [$threadID]);
    sqlRowsAffected('SET FOREIGN_KEY_CHECKS = 1', []);

    return [$hidden, $threadID, $postID, static fn(): array => forumPaths($hidden, $threadID, $postID, $openThread)];
}

function checkHiddenBoards(): void
{
    [$hidden, $threadID, $postID, $paths] = hiddenFixture();

    // Even a moderator depends on the access to the board.
    signIn('bob');
    acl($hidden, 'user', 3, array_fill_keys(BoardPermissionHandler::MOD_PERMISSIONS, 1));
    expectSame(
        ['thread page in another board'],
        array_values(array_diff(array_keys($paths()), leaks($paths()))),
        'A moderator with access finds the content everywhere'
    );
    foreach (['bob' => ['user', 3], 'guest' => ['group', 1]] as $viewer => [$type, $holderID]) {
        foreach (['canViewBoard', 'canEnterBoard', 'canReadThread'] as $permission) {
            sqlRowsAffected("DELETE FROM wcf1_acl_option_to_$type WHERE optionValue = 0", []);
            acl($hidden, $type, $holderID, [$permission => 0]);
            $viewer === 'guest' ? signInGuest() : signIn($viewer);
            // The title of a board without access is public if the board can be viewed.
            expectSame([], leaks($paths(), $permission === 'canViewBoard' ? 'secret|vault' : 'secret'), "$viewer sees nothing without $permission");
        }
    }

    // A redirect would end the process.
    acl($hidden, 'user', 3, ['canReadThread' => 0]);
    signIn('bob');
    $linkID = sqlValue('SELECT threadID FROM forum1_thread WHERE movedThreadID = ?', [$threadID]);
    expectSame(null, attempt(static fn() => renderPage(page\ThreadPage::class, ['id' => $linkID])), 'The link does not reveal the topic in its URL');
    expectSame(null, attempt(static function () use ($threadID) {
        (new PostAction([], 'quickReply', ['objectID' => $threadID, 'data' => ['message' => 'x']]))->validateAction();

        return 'allowed';
    }), 'Bob cannot reply');

    $child = modBoard('Child', ['parentID' => $hidden]);
    sqlRowsAffected('DELETE FROM wcf1_acl_option_to_user', []);
    acl($hidden, 'user', 3, ['canViewBoard' => 0]);
    acl($child, 'user', 3, ['canViewBoard' => 1, 'canReadThread' => 1]);
    $page = renderPage(page\BoardPage::class, ['id' => $child]);
    expectSame([true, false], [str_contains($page, 'Child'), str_contains($page, 'Vault')], 'The breadcrumbs skip a hidden parent');

    // The history shows and restores old versions.
    $entryID = sqlValue('SELECT entryID FROM wcf1_edit_history_entry WHERE objectID = ?', [$postID]);
    $revert = new EditHistoryEntryAction([$entryID], 'revert');
    expectSame(null, attempt(static fn() => $revert->validateAction() ?? 'allowed'), 'Bob cannot restore an old version');
}

function checkHiddenContent(): void
{
    [$hidden, $threadID, $postID, $paths] = hiddenFixture();
    $firstPostID = (new Thread($threadID))->firstPostID;
    acl($hidden, 'user', 3, [
        'canReadDeletedThread' => 0, 'canEnableThread' => 0, 'canReadDeletedPost' => 0, 'canEnablePost' => 0, 'canReadPrivateThread' => 0,
    ] + array_fill_keys(BoardPermissionHandler::MOD_PERMISSIONS, 1));

    foreach ([
        'trashed thread' => ['thread', 'isDeleted', $threadID, 'secret (topic(?! without)|reply)'],
        'disabled thread' => ['thread', 'isDisabled', $threadID, 'secret (topic(?! without)|reply)'],
        'trashed reply' => ['post', 'isDeleted', $postID, 'secret reply'],
        'disabled reply' => ['post', 'isDisabled', $postID, 'secret reply'],
        // A split or a deletion can leave a hidden post at the beginning.
        'trashed first post' => ['post', 'isDeleted', $firstPostID, 'secret topic message'],
        'disabled first post' => ['post', 'isDisabled', $firstPostID, 'secret topic message'],
        'private board' => ['board', 'isPrivate', $hidden, 'secret'],
    ] as $case => [$table, $column, $id, $secret]) {
        sqlRowsAffected("UPDATE forum1_$table SET $column = 1 WHERE {$table}ID = ?", [$id]);
        BoardEditor::resetCache();
        foreach (['alice', 'bob', 'guest'] as $viewer) {
            $viewer === 'guest' ? signInGuest() : signIn($viewer);
            // Known limit: the menus only check the permission for their action, and
            // the queue only knows which boards a moderator is responsible for.
            $known = $viewer !== 'bob' ? [] : ['thread interactions', 'post interactions', $table === 'board' ? '' : 'moderation queue'];
            expectSame([], array_values(array_diff(leaks($paths(), $secret), $known)), "$case: hidden from $viewer");
        }
        sqlRowsAffected("UPDATE forum1_$table SET $column = 0 WHERE {$table}ID = ?", [$id]);
    }

    BoardEditor::resetCache();
    acl($hidden, 'user', 3, ['canReadDeletedPost' => 1]);
    signIn('bob');
    sqlRowsAffected('UPDATE forum1_post SET isDeleted = 1, isDisabled = 1 WHERE postID = ?', [$postID]);
    expectSame([], leaks(['deleted posts' => $paths()['deleted posts']], 'secret reply'), 'The trash hides posts that Bob could not approve');
}

/** Runs a request and discards its changes. Returns true if it changed anything. */
function changes(Closure $request): bool
{
    $state = static fn(): array => [
        sqlRows('SELECT * FROM forum1_thread'),
        sqlRows('SELECT * FROM forum1_post'),
        sqlRows('SELECT * FROM forum1_thread_announcement'),
        sqlRows('SELECT * FROM forum1_thread_user_status'),
        sqlRows('SELECT * FROM forum1_board_user_status'),
    ];
    $before = $state();
    WCF::getDB()->beginTransaction();
    try {
        attempt($request);

        return $state() !== $before;
    } finally {
        WCF::getDB()->rollBackTransaction();
        newRequest();
    }
}

function setModeratorPermissions(int $userID, array $boards): void
{
    sqlRowsAffected('DELETE FROM wcf1_acl_option_to_user WHERE userID = ?', [$userID]);
    foreach ($boards as $boardID => $permissions) {
        acl($boardID, 'user', $userID, $permissions);
    }
}

function checkModerationEndpoints(): void
{
    signIn('dev');
    $boardID = modBoard('Board', ['enableMarkingAsDone' => 1, 'enableBestAnswer' => 1]);
    $threadID = modThread($boardID, 'Topic', 'dev', 100);
    $firstPostID = (new Thread($threadID))->firstPostID;
    $postID = modReply($threadID, 'dev', 90);
    $all = array_fill_keys(BoardPermissionHandler::MOD_PERMISSIONS, 1);

    $cases = [
        [threads\CloseThread::class, 'canCloseThread', $threadID, []],
        [threads\OpenThread::class, 'canCloseThread', $threadID, ['isClosed' => 1]],
        [threads\StickThread::class, 'canPinThread', $threadID, []],
        [threads\UnstickThread::class, 'canPinThread', $threadID, ['isSticky' => 1]],
        [threads\UnsetThreadAnnouncement::class, 'canStartAnnouncement', $threadID, ['isAnnouncement' => 1]],
        [threads\MarkThreadAsDone::class, 'canMarkAsDoneThread', $threadID, []],
        [threads\MarkThreadAsUndone::class, 'canMarkAsDoneThread', $threadID, ['isDone' => 1]],
        [threads\SoftDeleteThread::class, 'canDeleteThread', $threadID, []],
        [threads\RestoreThread::class, 'canRestoreThread', $threadID, ['isDeleted' => 1]],
        [threads\DeleteThread::class, 'canDeleteThreadCompletely', $threadID, []],
        [threads\DisableThread::class, 'canEnableThread', $threadID, []],
        [threads\EnableThread::class, 'canEnableThread', $threadID, ['isDisabled' => 1]],
        [posts\ClosePost::class, 'canClosePost', $postID, []],
        [posts\OpenPost::class, 'canClosePost', $postID, ['isClosed' => 1]],
        [posts\SoftDeletePost::class, 'canDeletePost', $postID, []],
        [posts\SoftDeletePost::class, 'canDeleteThread', $firstPostID, []],
        [posts\RestorePost::class, 'canRestorePost', $postID, ['isDeleted' => 1]],
        [posts\DeletePost::class, 'canDeletePostCompletely', $postID, []],
        [posts\DeletePost::class, 'canDeleteThreadCompletely', $firstPostID, []],
        [posts\DisablePost::class, 'canEnablePost', $postID, []],
        [posts\EnablePost::class, 'canEnablePost', $postID, ['isDisabled' => 1]],
        [posts\MarkPostAsBestAnswer::class, 'canMarkBestAnswer', $postID, []],
        [posts\UnmarkPostAsBestAnswer::class, 'canMarkBestAnswer', $postID, null],
    ];
    foreach ($cases as [$class, $permission, $id, $state]) {
        // The best answer is stored in the thread.
        $table = $state === null || str_contains($class, '\\threads\\') ? 'thread' : 'post';
        $tableID = $table === 'thread' ? $threadID : $id;
        $state ??= ['bestAnswerPostID' => $postID];
        $set = static function (array $state) use ($table, $tableID): void {
            foreach ($state as $column => $value) {
                sqlRowsAffected("UPDATE forum1_$table SET $column = ? WHERE {$table}ID = ?", [$value, $tableID]);
            }
        };
        $set($state);
        $run = static function (string $viewer, array $permissions) use ($class, $id, $boardID): bool {
            setModeratorPermissions(3, [$boardID => $permissions]);
            $viewer === 'guest' ? signInGuest() : signIn($viewer);

            return changes(static fn() => endpoint($class, $id));
        };
        expectSame([
            'only this permission' => true,
            'all but this permission' => false,
            'without access to the board' => false,
            'member' => false,
            'guest' => false,
        ], [
            'only this permission' => $run('bob', [$permission => 1, 'canReadDeletedThread' => 1, 'canReadDeletedPost' => 1]),
            'all but this permission' => $run('bob', [$permission => 0] + $all),
            'without access to the board' => $run('bob', ['canEnterBoard' => 0] + $all),
            'member' => $run('alice', []),
            'guest' => $run('guest', []),
        ], "$class with $permission");
        $set(array_map(static fn($value) => $value === $postID ? null : 0, $state));
    }

    // Alice only has rights in her own threads and posts.
    $own = modThread($boardID, 'Own', 'alice', 100);
    $ownPostID = modReply($own, 'alice', 90);
    $foreignPostID = modReply($own, 'dev', 80);
    signIn('alice');
    foreach ([
        'mark the own thread as done' => [true, threads\MarkThreadAsDone::class, $own],
        'mark a foreign thread as done' => [false, threads\MarkThreadAsDone::class, $threadID],
        'choose the best answer in the own thread' => [true, posts\MarkPostAsBestAnswer::class, $foreignPostID],
        'choose the best answer in a foreign thread' => [false, posts\MarkPostAsBestAnswer::class, $postID],
        'trash the own thread' => [false, posts\SoftDeletePost::class, (new Thread($own))->firstPostID],
        'trash the own reply' => [true, posts\SoftDeletePost::class, $ownPostID],
        'trash a foreign reply' => [false, posts\SoftDeletePost::class, $foreignPostID],
        'delete the own reply for good' => [false, posts\DeletePost::class, $ownPostID],
    ] as $case => [$expected, $class, $id]) {
        expectSame($expected, changes(static fn() => endpoint($class, $id)), "An author may or may not $case");
    }
    expectSame([true, false], [(new Post($ownPostID))->canEdit(), (new Post($foreignPostID))->canEdit()], 'An author only edits the own posts');
    sqlRowsAffected('UPDATE forum1_thread SET isClosed = 1 WHERE threadID = ?', [$own]);
    newRequest();
    expectSame([false, false], [(new Post($ownPostID))->canEdit(), (new Post($ownPostID))->canTrash()], 'Closing a thread ends these rights');

    // Subscriptions are open to every reader, but only to readers.
    foreach (['canReadThread' => 1, 'canEnterBoard' => 0] as $permission => $value) {
        setModeratorPermissions(2, [$boardID => [$permission => $value]]);
        foreach ([threads\SetThreadSubscription::class => $threadID, boards\SetBoardSubscription::class => $boardID] as $class => $id) {
            expectSame((bool)$value, changes(static fn() => endpoint($class, $id, ['status' => 'watching'])), "$class with $permission = $value");
        }
    }
}

function checkModerationDialogs(): void
{
    signIn('dev');
    $source = modBoard('Source');
    $target = modBoard('Target');
    $threadID = modThread($source, 'Topic', 'dev', 100);
    $postID = modReply($threadID, 'dev', 90);
    $secondPostID = modReply($threadID, 'dev', 85);
    $otherID = modThread($target, 'Other', 'dev', 80);
    $otherPostID = modReply($otherID, 'dev', 70);
    $all = array_fill_keys(BoardPermissionHandler::MOD_PERMISSIONS, 1);

    // Class, permission, objects and fields. The last value tells if the target board matters.
    $cases = [
        [ThreadMoveDialogAction::class, 'canMoveThread', ['id' => $threadID], ['boardID' => $target], true],
        [ThreadMoveDialogAction::class, 'canMoveThread', ['ids' => [$threadID, $otherID]], ['boardID' => $target], true],
        [ThreadMergeDialogAction::class, 'canMergeThread', ['id' => $threadID], ['targetThread' => $otherID], true],
        [ThreadMergeDialogAction::class, 'canMergeThread', ['ids' => [$threadID, $otherID]], ['targetThreadID' => $threadID], true],
        [ThreadAnnouncementDialogAction::class, 'canStartAnnouncement', ['id' => $threadID], ['boardIDs' => [$target]], true],
        [ThreadEditDialogAction::class, 'canEditThread', ['id' => $threadID], ['topic' => 'Changed'], false],
        [PostMoveDialogAction::class, 'canMovePost', ['id' => $postID], ['target' => 'existing', 'threadID' => $otherID], true],
        [PostMoveDialogAction::class, 'canMovePost', ['id' => $postID], ['target' => 'new', 'boardID' => $target, 'topic' => 'New'], true],
        [PostMoveDialogAction::class, 'canMovePost', ['ids' => [$postID, $otherPostID]], ['target' => 'new', 'boardID' => $source, 'topic' => 'New'], true],
        [PostCopyDialogAction::class, 'canMovePost', ['id' => $postID], ['target' => 'existing', 'threadID' => $otherID], true],
        [PostCopyDialogAction::class, 'canMovePost', ['id' => $postID], ['target' => 'new', 'boardID' => $target, 'topic' => 'New'], true],
        [PostMergeDialogAction::class, 'canMergePost', ['ids' => [$postID, $secondPostID]], ['targetPostID' => $postID], false],
    ];
    foreach ($cases as $key => [$class, $permission, $query, $fields, $hasTarget]) {
        $run = static function (string $viewer, array $inSource, array $inTarget) use ($class, $query, $fields, $source, $target): bool {
            setModeratorPermissions(3, [$source => $inSource, $target => $inTarget]);
            $viewer === 'guest' ? signInGuest() : signIn($viewer);

            return changes(static fn() => dialog($class, $query, $fields));
        };
        $results = [
            'only this permission' => $run('bob', [$permission => 1], [$permission => 1]),
            // The author of the first post may edit the topic, too.
            'not in the source' => $run('bob', [$permission => 0, 'canEditPost' => 0] + $all, $all),
            'source without access' => $run('bob', ['canReadThread' => 0] + $all, $all),
            'not in the target' => $run('bob', $all, [$permission => 0] + $all),
            'target without access' => $run('bob', $all, ['canReadThread' => 0] + $all),
            'member' => $run('alice', [], []),
            'guest' => $run('guest', [], []),
        ];
        expectSame([
            'only this permission' => true,
            'not in the source' => false,
            'source without access' => false,
            'not in the target' => !$hasTarget,
            'target without access' => !$hasTarget,
            'member' => false,
            'guest' => false,
        ], $results, "$class ($key)");
    }
    setModeratorPermissions(3, [$source => $all, $target => $all]);
    signIn('bob');
    expectSame(false, changes(static fn() => dialog(PostMergeDialogAction::class, ['ids' => [$postID, $otherPostID]], ['targetPostID' => $postID])), 'Posts of different threads are not merged');
}
