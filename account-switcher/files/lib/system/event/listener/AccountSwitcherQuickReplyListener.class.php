<?php

namespace wcf\system\event\listener;

use forum\data\post\Post;
use forum\data\post\PostAction;
use wcf\system\exception\UserInputException;
use wcf\system\user\WriteAsHandler;
use wcf\system\WCF;

/**
 * Writes a quick reply in the forum with the selected account.
 *
 * @license GNU Lesser General Public License <http://opensource.org/licenses/lgpl-license.php>
 */
final class AccountSwitcherQuickReplyListener implements IParameterizedEventListener
{
    /**
     * @var string[]
     */
    private array $tmpHashes = [];

    #[\Override]
    public function execute($eventObj, $className, $eventName, array &$parameters)
    {
        $handler = WriteAsHandler::getInstance();

        // Fired by the quick reply manager once the message has been validated.
        if ($eventName === 'createMessage') {
            $handler->transferAttachments($this->tmpHashes);

            return;
        }

        \assert($eventObj instanceof PostAction);
        if ($eventObj->getActionName() !== 'quickReply') {
            return;
        }

        switch ($eventName) {
            case 'initializeAction':
                $this->start($eventObj);
                break;

            case 'afterQuickReply':
                // The new post contains the buttons of the other account.
                if ($handler->isActive() && isset($parameters['template'])) {
                    $parameters = [
                        'objectID' => $parameters['objectID'],
                        'url' => (new Post($parameters['objectID']))->getLink(),
                    ];
                }
                break;

            case 'finalizeAction':
                $handler->stop();
                break;
        }
    }

    private function start(PostAction $action): void
    {
        $parameters = $action->getParameters();
        $userID = \intval($parameters[WriteAsHandler::PARAMETER_NAME] ?? 0);
        if (!$userID) {
            return;
        }

        $error = WriteAsHandler::getInstance()->start($userID);
        if ($error !== null) {
            throw new UserInputException(
                'message',
                WCF::getLanguage()->getDynamicVariable('wcf.accountSwitcher.switch.error.' . $error)
            );
        }

        $tmpHash = $parameters['data']['tmpHash'] ?? '';
        $this->tmpHashes = \is_string($tmpHash) ? \explode(',', $tmpHash) : [];
    }
}
