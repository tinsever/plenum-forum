<?php

namespace wcf\system\endpoint\controller\accountSwitcher;

use wcf\system\user\LinkedAccountHandler;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use wcf\system\endpoint\IController;
use wcf\system\endpoint\PostRequest;
use wcf\system\exception\PermissionDeniedException;
use wcf\system\WCF;

/**
 * Marks the notifications of all other linked accounts as read.
 *
 * @license GNU Lesser General Public License <http://opensource.org/licenses/lgpl-license.php>
 */
#[PostRequest('/account-switcher/notifications/mark-all-as-read')]
final class MarkNotificationsAsRead implements IController
{
    #[\Override]
    public function __invoke(ServerRequestInterface $request, array $variables): ResponseInterface
    {
        $handler = LinkedAccountHandler::getInstance();
        if (!$handler->isAvailable()) {
            throw new PermissionDeniedException();
        }

        $handler->markLinkedNotificationsAsRead(WCF::getUser()->userID);

        return new JsonResponse([]);
    }
}
