<?php

use forum\data\board\Board;
use forum\data\board\BoardCache;
use forum\data\board\BoardEditor;
use forum\data\post\Post;
use forum\data\post\PostAction;
use forum\data\post\PostEditor;
use forum\data\thread\Thread;
use forum\data\thread\ThreadEditor;
use wcf\data\user\notification\UserNotificationEditor;
use wcf\data\user\User;
use wcf\system\acl\ACLHandler;
use wcf\system\exception\UserInputException;
use wcf\system\user\LinkedAccountHandler;
use wcf\system\user\WriteAsHandler;
use wcf\system\WCF;

/** The order and the main account are shared by all accounts of a group. */
function checkAccountOrder(): void
{
    $handler = LinkedAccountHandler::getInstance();
    $alice = WCF::getUser();
    $bob = User::getUserByUsername('bob');
    $dev = User::getUserByUsername('dev');
    $names = static fn(User $user): array => array_map(
        static fn($account) => $account->username,
        $handler->getAccounts($user->userID)
    );

    expectSame(['alice'], $names($alice), 'An account without links is the only one');
    $handler->setMainAccount($alice->userID);
    expectSame(null, $handler->getMainAccountID($alice->userID), 'An account without links is no main account');

    $handler->link($bob, $dev);
    $handler->setMainAccount($dev->userID);
    expectSame(['dev', 'bob'], $names($bob), 'The main account moves to the top');
    $handler->link($alice, $bob);
    expectSame(['alice', 'dev', 'bob'], $names($dev), 'Merged groups keep their order');
    expectSame($dev->userID, $handler->getMainAccountID($alice->userID), 'Merged groups keep the main account');

    $handler->setShowOrder($alice->userID, [$bob->userID, 99999, $dev->userID]);
    expectSame(['bob', 'dev', 'alice'], $names($dev), 'Missing accounts are appended, unknown ones ignored');
    expectSame($dev->userID, $handler->getMainAccountID($alice->userID), 'Sorting keeps the main account');
    $handler->setMainAccount($alice->userID);
    expectSame($alice->userID, $handler->getMainAccountID($bob->userID), 'There is only one main account');

    $handler->unlink($alice->userID);
    expectSame(null, $handler->getMainAccountID($bob->userID), 'The group loses a main account that leaves it');
    $handler->unlink($bob->userID);

    // Two groups with a main account each.
    $handler->link($alice, $bob);
    $handler->setMainAccount($alice->userID);
    $handler->setMainAccount($bob->userID);
    expectSame(['bob', 'alice'], $names($alice), 'The last main account is at the top');
}

/** The unread items of an account lead directly to a single item. */
function checkUnreadUrls(): void
{
    $handler = LinkedAccountHandler::getInstance();
    $bob = User::getUserByUsername('bob');
    WCF::getDB()->prepare('UPDATE wcf1_user_notification SET confirmTime = 1 WHERE userID = ?')->execute([$bob->userID]);
    $notify = static fn(): int => UserNotificationEditor::create([
        'packageID' => 1, 'eventID' => 1, 'objectID' => 1, 'userID' => $bob->userID, 'time' => TIME_NOW,
    ])->notificationID;

    $first = $notify();
    $url = $handler->getUnreadUrl($bob->userID, 'notifications');
    expectSame(true, str_contains($url, "notification-confirm/$first/"), "A single notification is opened: $url");
    $notify();
    $url = $handler->getUnreadUrl($bob->userID, 'notifications');
    expectSame(true, str_contains($url, 'notification-list/'), "Several notifications open the list: $url");
}

/** Replies written with a linked account belong to it and use its permissions. */
function checkWriteAs(): void
{
    $alice = WCF::getUser();
    $bob = User::getUserByUsername('bob');
    $dev = User::getUserByUsername('dev');
    $board = BoardEditor::create(['title' => 'Write as']);
    BoardCache::getInstance()->reload();
    BoardEditor::resetCache();
    $thread = fixtureThread($board->boardID, TIME_NOW - 10);
    PostEditor::create(['threadID' => $thread->threadID, 'time' => $thread->time, 'message' => '<p>Post</p>']);
    (new ThreadEditor($thread))->rebuild();

    $reply = static function (array $parameters) use ($thread): array {
        WCF::getDB()->prepare('DELETE FROM wcf1_flood_control')->execute();
        $action = new PostAction([], 'quickReply', $parameters + [
            'objectID' => $thread->threadID,
            'lastPostTime' => TIME_NOW - 5,
            'pageNo' => 1,
            'data' => ['message' => '<p>Reply</p>'],
        ]);
        $action->validateAction();

        return $action->executeAction()['returnValues'];
    };
    $attempt = static function (int $userID) use ($reply, $alice): bool {
        try {
            $reply(['writeAsUserID' => $userID]);
        } catch (UserInputException) {
            expectSame($alice->userID, WCF::getUser()->userID, 'A rejected account does not become active');

            return false;
        }

        return true;
    };

    $own = $reply([]);
    expectSame($alice->userID, (new Post($own['objectID']))->userID, 'A reply without a selection belongs to the active user');
    expectSame(true, isset($own['template']), 'The own reply is added to the page');
    expectSame(false, $attempt($bob->userID), 'Accounts without a link are rejected');

    $handler = LinkedAccountHandler::getInstance();
    $handler->link($alice, $bob);
    $attachment = static function (int $userID, string $tmpHash): int {
        WCF::getDB()->prepare("INSERT INTO wcf1_attachment (objectTypeID, objectID, userID, tmpHash, filename, uploadTime)
            SELECT objectTypeID, NULL, ?, ?, 'a.txt', ? FROM wcf1_object_type WHERE objectType = 'com.tinsever.forum.post'
                AND definitionID = (SELECT definitionID FROM wcf1_object_type_definition WHERE definitionName = 'com.woltlab.wcf.attachment.objectType')")
            ->execute([$userID, $tmpHash, TIME_NOW]);

        return WCF::getDB()->getInsertID('wcf1_attachment', 'attachmentID');
    };
    $row = static function (int $attachmentID): array {
        $statement = WCF::getDB()->prepare('SELECT objectID, userID FROM wcf1_attachment WHERE attachmentID = ?');
        $statement->execute([$attachmentID]);

        return array_map('intval', $statement->fetchSingleRow());
    };
    $mine = $attachment($alice->userID, 'hash-a');
    $foreign = $attachment($dev->userID, 'hash-a');
    $linked = $reply([
        'writeAsUserID' => $bob->userID,
        'data' => ['message' => '<p>Linked</p>', 'tmpHash' => 'hash-a'],
    ]);
    $post = new Post($linked['objectID']);
    expectSame([$bob->userID, 'bob'], [$post->userID, $post->username], 'The reply belongs to the selected account');
    expectSame($alice->userID, WCF::getUser()->userID, 'The active user is restored');
    expectSame([false, $post->getLink()], [isset($linked['template']), $linked['url'] ?? null], 'The page is reloaded');
    expectSame(['objectID' => $post->postID, 'userID' => $bob->userID], $row($mine), 'The uploaded attachment belongs to the reply');
    expectSame(['objectID' => 0, 'userID' => $dev->userID], $row($foreign), 'Attachments of other users are not taken over');

    // The thread is closed, bob may open it but the form of alice did not show the box.
    $permission = static function (User $user, string $name, int $value) use ($board): void {
        WCF::getDB()->prepare('REPLACE INTO wcf1_acl_option_to_user (optionID, objectID, userID, optionValue)
            SELECT optionID, ?, ?, ? FROM wcf1_acl_option WHERE objectTypeID = ? AND optionName = ?')->execute([
            $board->boardID, $user->userID, $value,
            ACLHandler::getInstance()->getObjectTypeID('com.tinsever.forum.board'), $name,
        ]);
        BoardEditor::resetCache();
    };
    $permission($bob, 'canCloseThread', 1);
    $permission($bob, 'canReplyClosedThread', 1);
    (new ThreadEditor($thread))->update(['isClosed' => 1]);
    \forum\system\cache\runtime\ThreadRuntimeCache::getInstance()->removeObject($thread->threadID);
    $reply(['writeAsUserID' => $bob->userID]);
    expectSame(1, (new Thread($thread->threadID))->isClosed, 'The reply does not open the thread');
    $reply(['writeAsUserID' => $bob->userID, 'hasCloseThread' => 1]);
    expectSame(0, (new Thread($thread->threadID))->isClosed, 'Clearing the box opens the thread');
    \forum\system\cache\runtime\ThreadRuntimeCache::getInstance()->removeObject($thread->threadID);

    $writeAs = WriteAsHandler::getInstance();
    $names = static fn(): array => array_map(
        static fn($account) => $account->username,
        $writeAs->getAccounts(static fn(User $user) => (new Thread($thread->threadID))->canReply($user))
    );
    $canStart = static fn(User $user): bool => (new Board($board->boardID))->canStartThread($user);
    expectSame(['alice', 'bob'], $names(), 'Both accounts can be selected');
    expectSame(true, $canStart($bob), 'The linked account may start threads');
    $permission($bob, 'canReplyThread', 0);
    $permission($bob, 'canStartThread', 0);
    expectSame([], $names(), 'Accounts that may not reply are left out');
    expectSame([false, true], [$canStart($bob), $canStart($alice)], 'Permissions are checked for the given user');
    $permission($bob, 'canReplyThread', 1);

    WCF::getDB()->prepare('UPDATE wcf1_user SET multifactorActive = 1 WHERE userID = ?')->execute([$bob->userID]);
    expectSame(false, $attempt($bob->userID), 'Accounts with multi-factor authentication are rejected');
    WCF::getDB()->prepare('UPDATE wcf1_user SET multifactorActive = 0, banned = 1 WHERE userID = ?')->execute([$bob->userID]);
    expectSame(false, $attempt($bob->userID), 'Banned accounts are rejected');
}

/** All features are disabled, but the accounts stay linked and keep their settings. */
function checkSwitches(): void
{
    $handler = LinkedAccountHandler::getInstance();
    $alice = WCF::getUser();
    $bob = User::getUserByUsername('bob');
    $handler->link($alice, $bob);
    $handler->setMainAccount($bob->userID);
    UserNotificationEditor::create([
        'packageID' => 1, 'eventID' => 1, 'objectID' => 1, 'userID' => $bob->userID, 'time' => TIME_NOW,
    ]);

    expectSame(true, $handler->isAvailable(), 'The account switcher itself stays available');
    expectSame(null, $handler->getSwitchError($bob), 'Switching stays possible');
    expectSame(0, $handler->getUnreadCountOfOtherAccounts(), 'Unread items are not counted');
    expectSame(false, $handler->canCreateAccounts(), 'Accounts cannot be created');
    expectSame(
        [null, $bob->userID],
        [$handler->getVisibleMainAccountID($alice->userID), $handler->getMainAccountID($alice->userID)],
        'The main account is hidden but kept'
    );
    expectSame([], WriteAsHandler::getInstance()->getAccounts(static fn(): bool => true), 'No account can be selected');
    expectSame('notPermitted', WriteAsHandler::getInstance()->start($bob->userID), 'Writing with another account is rejected');
    expectSame($alice->userID, WCF::getUser()->userID, 'The active user stays the same');

    $request = new \Laminas\Diactoros\ServerRequest();
    foreach ([
        'main account' => [new \wcf\system\endpoint\controller\accountSwitcher\SetMainAccount(), ['id' => $alice->userID]],
        'order' => [new \wcf\system\endpoint\controller\accountSwitcher\GetShowOrder(), []],
        'new order' => [new \wcf\system\endpoint\controller\accountSwitcher\ChangeShowOrder(), []],
    ] as $name => [$controller, $variables]) {
        $rejected = false;
        try {
            $controller($request, $variables);
        } catch (\wcf\system\exception\PermissionDeniedException) {
            $rejected = true;
        }
        expectSame(true, $rejected, "The endpoint is disabled: $name");
    }
}
