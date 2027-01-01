<?php

namespace wcf\system\endpoint\controller\accountSwitcher;

use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use wcf\system\endpoint\IController;
use wcf\system\endpoint\PostRequest;
use wcf\system\exception\IllegalLinkException;
use wcf\system\exception\PermissionDeniedException;
use wcf\system\user\LinkedAccountHandler;
use wcf\system\WCF;

/**
 * Makes one of the linked accounts the main account.
 *
 * @license GNU Lesser General Public License <http://opensource.org/licenses/lgpl-license.php>
 */
#[PostRequest('/account-switcher/accounts/{id:\d+}/main')]
final class SetMainAccount implements IController
{
    #[\Override]
    public function __invoke(ServerRequestInterface $request, array $variables): ResponseInterface
    {
        $handler = LinkedAccountHandler::getInstance();
        if (!$handler->canSetMainAccount()) {
            throw new PermissionDeniedException();
        }

        $userID = \intval($variables['id']);
        if (!\in_array($userID, $handler->getGroupUserIDs(WCF::getUser()->userID), true)) {
            throw new IllegalLinkException();
        }

        $handler->setMainAccount($userID);

        return new JsonResponse([]);
    }
}
