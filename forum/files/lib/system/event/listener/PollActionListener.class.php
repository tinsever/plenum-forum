<?php

namespace forum\system\event\listener;

use forum\data\post\Post;
use wcf\data\object\type\ObjectTypeCache;
use wcf\data\poll\Poll;
use wcf\data\poll\PollAction;
use wcf\system\event\listener\IParameterizedEventListener;
use wcf\system\poll\PollManager;

/**
 * Denies access to the voters of polls in posts that the user cannot read, WSC
 * does not check the post for this action.
 *
 * @license GNU Lesser General Public License <http://opensource.org/licenses/lgpl-license.php>
 */
final class PollActionListener implements IParameterizedEventListener
{
    #[\Override]
    public function execute($eventObj, $className, $eventName, array &$parameters)
    {
        \assert($eventObj instanceof PollAction);
        if ($eventObj->getActionName() !== 'getGroupedUserList') {
            return;
        }

        $poll = new Poll($eventObj->getParameters()['pollID']);
        $objectTypeID = ObjectTypeCache::getInstance()->getObjectTypeIDByName('com.woltlab.wcf.poll', Post::OBJECT_TYPE);
        if ($poll->objectTypeID == $objectTypeID) {
            // throws an exception if the post is not readable
            PollManager::getInstance()->getRelatedObject($poll);
        }
    }
}
