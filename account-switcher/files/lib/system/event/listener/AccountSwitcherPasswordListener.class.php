<?php

namespace wcf\system\event\listener;

use wcf\data\user\UserAction;
use wcf\system\user\LinkedAccountHandler;

/**
 * Removes the links of an account when its password changes. Someone who knew
 * the old password could otherwise keep access through a link.
 *
 * @license GNU Lesser General Public License <http://opensource.org/licenses/lgpl-license.php>
 */
final class AccountSwitcherPasswordListener implements IParameterizedEventListener
{
    #[\Override]
    public function execute($eventObj, $className, $eventName, array &$parameters)
    {
        \assert($eventObj instanceof UserAction);
        if ($eventObj->getActionName() !== 'update' || ($eventObj->getParameters()['data']['password'] ?? '') === '') {
            return;
        }

        foreach ($eventObj->getObjects() as $user) {
            LinkedAccountHandler::getInstance()->unlink($user->userID);
        }
    }
}
