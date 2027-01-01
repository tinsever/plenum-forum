<?php

namespace wcf\system\endpoint\controller\accountSwitcher;

use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use wcf\data\user\UserProfile;
use wcf\system\endpoint\IController;
use wcf\system\endpoint\PostRequest;
use wcf\system\exception\PermissionDeniedException;
use wcf\system\showOrder\ShowOrderHandler;
use wcf\system\showOrder\ShowOrderItem;
use wcf\system\user\LinkedAccountHandler;
use wcf\system\WCF;

/**
 * Saves the order of the linked accounts.
 *
 * @license GNU Lesser General Public License <http://opensource.org/licenses/lgpl-license.php>
 */
#[PostRequest('/account-switcher/accounts/show-order')]
final class ChangeShowOrder implements IController
{
    #[\Override]
    public function __invoke(ServerRequestInterface $request, array $variables): ResponseInterface
    {
        $handler = LinkedAccountHandler::getInstance();
        if (!$handler->isAvailable()) {
            throw new PermissionDeniedException();
        }

        $userID = WCF::getUser()->userID;
        $items = (new ShowOrderHandler(\array_map(
            static fn(UserProfile $account) => new ShowOrderItem($account->userID, $account->username),
            $handler->getAccounts($userID)
        )))->getSortedItemsFromRequest($request);
        $handler->setShowOrder($userID, \array_map(static fn(ShowOrderItem $item) => $item->id, $items));

        return new JsonResponse([]);
    }
}
