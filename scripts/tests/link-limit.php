<?php

use wcf\data\user\User;
use wcf\data\user\UserAction;
use wcf\system\exception\NamedUserException;
use wcf\system\user\LinkedAccountHandler;
use wcf\system\WCF;

/**
 * Two members of one group link another account each. The second request starts
 * before the first one commits. The limit is three accounts.
 */
function checkLinkLimit(string $scenario): void
{
    $handler = LinkedAccountHandler::getInstance();
    $user = static fn(string $name): User => User::getUserByUsername($name);
    if ($scenario === 'link-second') {
        try {
            $handler->link($user('bob'), $user('carol'));
        } catch (NamedUserException) {
            // The parent process checks the result.
        }

        return;
    }

    (new UserAction([], 'create', [
        'data' => ['username' => 'carol', 'email' => 'carol@example.test', 'password' => 'carol'],
    ]))->executeAction();
    $handler->link($user('alice'), $user('bob'));

    $db = WCF::getDB();
    $db->beginTransaction();
    $handler->link($user('alice'), $user('dev'));
    $second = proc_open(
        [PHP_BINARY, $_SERVER['argv'][0], $GLOBALS['core'], 'link-second'],
        [STDIN, STDOUT, STDERR],
        $pipes
    );
    $waiting = $db->prepare("SELECT COUNT(*) FROM information_schema.INNODB_TRX WHERE trx_state = 'LOCK WAIT'");
    $deadline = microtime(true) + 20;
    do {
        usleep(100000);
        $waiting->execute();
        $isWaiting = $waiting->fetchSingleColumn() > 0;
    } while (!$isWaiting && microtime(true) < $deadline);
    $db->commitTransaction();
    expectSame(true, $isWaiting, 'The second request waits for the first one');
    expectSame(0, proc_close($second), 'The second request ends without an unexpected error');

    $statement = $db->prepare('SELECT COUNT(*) FROM wcf1_account_switcher_member');
    $statement->execute();
    expectSame(3, $statement->fetchSingleColumn(), 'Simultaneous links respect the limit');

    $handler->unlink($user('dev')->userID);
    $handler->unlink($user('bob')->userID);
    $statement->execute();
    expectSame(0, $statement->fetchSingleColumn(), 'The last account does not stay in a group');
}
