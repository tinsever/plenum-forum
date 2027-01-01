<?php

namespace wcf\system\endpoint\controller\accountSwitcher;

use wcf\system\user\LinkedAccountHandler;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use wcf\data\user\User;
use wcf\http\Helper;
use wcf\system\application\ApplicationHandler;
use wcf\system\endpoint\IController;
use wcf\system\endpoint\PostRequest;
use wcf\system\exception\PermissionDeniedException;
use wcf\system\WCF;

/**
 * Logs the active user into one of their linked accounts.
 *
 * @license GNU Lesser General Public License <http://opensource.org/licenses/lgpl-license.php>
 */
#[PostRequest('/account-switcher/accounts/{id:\d+}/switch')]
final class SwitchAccount implements IController
{
    #[\Override]
    public function __invoke(ServerRequestInterface $request, array $variables): ResponseInterface
    {
        $handler = LinkedAccountHandler::getInstance();
        if (!$handler->isAvailable()) {
            throw new PermissionDeniedException();
        }

        $parameters = Helper::mapApiParameters($request, SwitchAccountParameters::class);

        $target = new User(\intval($variables['id']));
        $error = $handler->getSwitchError($target);
        if ($error !== null) {
            // WSC would replace the message of an exception.
            return new JsonResponse([
                'type' => 'invalid_request_error',
                'code' => $error,
                'message' => WCF::getLanguage()->getDynamicVariable('wcf.accountSwitcher.switch.error.' . $error),
                'param' => 'id',
            ], 400);
        }

        // Only ever return to pages of this community.
        $returnUrl = $parameters->returnUrl;
        if ($returnUrl !== '' && !ApplicationHandler::getInstance()->isInternalURL($returnUrl)) {
            $returnUrl = '';
        }

        $unreadUrl = null;
        if ($parameters->open !== '') {
            $unreadUrl = $returnUrl = $handler->getUnreadUrl($target->userID, $parameters->open);
        }

        return new JsonResponse([
            'redirectUrl' => $handler->switchTo($target, $returnUrl) ?? $unreadUrl,
        ]);
    }
}

/** @internal */
final class SwitchAccountParameters
{
    /**
     * @param ''|'notifications'|'conversations' $open
     */
    public function __construct(
        public readonly string $returnUrl = '',
        public readonly string $open = '',
    ) {}
}
