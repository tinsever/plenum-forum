<?php

namespace wcf\system\endpoint\controller\accountSwitcher;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use wcf\data\user\UserProfile;
use wcf\system\endpoint\GetRequest;
use wcf\system\endpoint\IController;
use wcf\system\exception\PermissionDeniedException;
use wcf\system\showOrder\ShowOrderHandler;
use wcf\system\showOrder\ShowOrderItem;
use wcf\system\user\LinkedAccountHandler;
use wcf\system\WCF;

/**
 * Returns the order of the linked accounts.
 *
 * @license GNU Lesser General Public License <http://opensource.org/licenses/lgpl-license.php>
 */
#[GetRequest('/account-switcher/accounts/show-order')]
final class GetShowOrder implements IController
{
    #[\Override]
    public function __invoke(ServerRequestInterface $request, array $variables): ResponseInterface
    {
        if (!LinkedAccountHandler::getInstance()->isAvailable()) {
            throw new PermissionDeniedException();
        }

        return (new ShowOrderHandler(\array_map(
            static fn(UserProfile $account) => new ShowOrderItem($account->userID, $account->username),
            LinkedAccountHandler::getInstance()->getAccounts(WCF::getUser()->userID)
        )))->toJsonResponse();
    }
}
