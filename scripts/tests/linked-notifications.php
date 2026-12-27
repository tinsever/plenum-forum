<?php

use forum\system\post\PostNotificationHandler;
use wcf\data\user\notification\UserNotification;
use wcf\data\user\notification\UserNotificationEditor;
use wcf\data\user\User;
use wcf\system\user\LinkedAccountHandler;
use wcf\system\user\notification\UserNotificationHandler;
use wcf\system\WCF;

function checkLinkedNotifications(): void
{
    $alice = WCF::getUser();
    $bob = User::getUserByUsername('bob');
    $dev = User::getUserByUsername('dev');

    $event = UserNotificationHandler::getInstance()->getEvents(PostNotificationHandler::OBJECT_TYPE)['post'];
    $notify = static fn(User $user, int $confirmTime = 0): int => UserNotificationEditor::create([
        'packageID' => $event->packageID,
        'eventID' => $event->eventID,
        'objectID' => 1,
        'userID' => $user->userID,
        'time' => TIME_NOW,
        'confirmTime' => $confirmTime,
    ])->notificationID;
    $confirmedAt = static fn(int $id): int => (new UserNotification($id))->confirmTime;

    $own = $notify($alice);
    $linked = $notify($bob);
    $readBefore = $notify($bob, TIME_NOW - 5);
    $unrelated = $notify($dev);

    $handler = LinkedAccountHandler::getInstance();
    $handler->markLinkedNotificationsAsRead($alice->userID);
    expectSame(0, $confirmedAt($linked), 'Accounts without a link keep their notifications');

    $handler->link($alice, $bob);
    expectSame(1, $handler->getUnreadCounts([$bob->userID])[$bob->userID]['notifications'], 'The linked account starts with one unread notification');
    $handler->markLinkedNotificationsAsRead($alice->userID);
    expectSame(TIME_NOW, $confirmedAt($linked), 'Notifications of linked accounts are read');
    expectSame(TIME_NOW - 5, $confirmedAt($readBefore), 'Notifications read before keep their time');
    expectSame(0, $confirmedAt($own), 'The active account keeps its notifications');
    expectSame(0, $confirmedAt($unrelated), 'Other accounts keep their notifications');
    expectSame(0, $handler->getUnreadCountOfOtherAccounts(), 'The badge of the switcher is empty');
}
