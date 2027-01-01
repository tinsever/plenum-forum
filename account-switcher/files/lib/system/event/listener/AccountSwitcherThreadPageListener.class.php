<?php

namespace wcf\system\event\listener;

use forum\page\ThreadPage;
use wcf\data\user\User;
use wcf\system\user\WriteAsHandler;
use wcf\system\WCF;

/**
 * Provides the accounts for the quick reply of a thread in the forum.
 *
 * @license GNU Lesser General Public License <http://opensource.org/licenses/lgpl-license.php>
 */
final class AccountSwitcherThreadPageListener implements IParameterizedEventListener
{
    #[\Override]
    public function execute($eventObj, $className, $eventName, array &$parameters)
    {
        \assert($eventObj instanceof ThreadPage);
        $thread = $eventObj->thread;

        WCF::getTPL()->assign([
            'accountSwitcherWriteAsAccounts' => $thread->canReply()
                ? WriteAsHandler::getInstance()->getAccounts(static fn(User $user) => $thread->canReply($user))
                : [],
        ]);
    }
}
