<?php

namespace wcf\page;

use wcf\system\user\LinkedAccountHandler;
use wcf\data\user\UserProfile;
use wcf\page\AbstractPage;
use wcf\system\menu\user\UserMenu;
use wcf\system\request\LinkHandler;
use wcf\system\user\authentication\TReauthenticationCheck;
use wcf\system\WCF;

/**
 * Lists the accounts linked with the active user.
 *
 * The page stays accessible without the permission to use the switcher, so
 * that users can always remove existing links.
 *
 * @license GNU Lesser General Public License <http://opensource.org/licenses/lgpl-license.php>
 */
final class AccountSwitcherPage extends AbstractPage
{
    use TReauthenticationCheck;

    /**
     * @inheritDoc
     */
    public $loginRequired = true;

    /**
     * @inheritDoc
     */
    public $neededModules = ['MODULE_ACCOUNT_SWITCHER'];

    /**
     * @var UserProfile[]
     */
    private array $accounts = [];

    /**
     * @var array<int, int>
     */
    private array $linkTimes = [];

    /**
     * @var array<int, array{notifications: int, conversations: int}>
     */
    private array $unreadCounts = [];

    /**
     * Name of the dialog that is opened with the page.
     */
    private string $openDialog = '';

    #[\Override]
    public function readParameters()
    {
        parent::readParameters();

        // Adding an account requires the password of the active account.
        foreach (['link', 'create'] as $dialog) {
            if (isset($_GET[$dialog]) && LinkedAccountHandler::getInstance()->isAvailable()) {
                $this->openDialog = $dialog;
                $this->requestReauthentication($this->getDialogUrl($dialog));
            }
        }
    }

    #[\Override]
    public function readData()
    {
        parent::readData();

        $handler = LinkedAccountHandler::getInstance();
        $userID = WCF::getUser()->userID;

        if ($handler->getGroupUserIDs($userID) !== []) {
            $this->accounts = $handler->getAccounts($userID);
        }
        $userIDs = \array_map(static fn(UserProfile $account) => $account->userID, $this->accounts);
        $this->linkTimes = $handler->getLinkTimes($userIDs);
        $this->unreadCounts = $handler->getUnreadCounts($userIDs);
    }

    #[\Override]
    public function assignVariables()
    {
        parent::assignVariables();

        $handler = LinkedAccountHandler::getInstance();
        $userID = WCF::getUser()->userID;
        $isAvailable = $handler->isAvailable();
        $isLimitReached = $handler->isLimitReached($userID);

        WCF::getTPL()->assign([
            'accounts' => $this->accounts,
            'mainAccountID' => $handler->getVisibleMainAccountID($userID),
            'canSetMainAccount' => $handler->canSetMainAccount(),
            'canSort' => $handler->canSort(),
            'linkTimes' => $this->linkTimes,
            'unreadCounts' => $this->unreadCounts,
            'isAvailable' => $isAvailable,
            'isLimitReached' => $isLimitReached,
            'canLink' => $isAvailable && !$isLimitReached,
            'canCreate' => $handler->canCreateAccounts() && !$isLimitReached,
            'needsReauthentication' => WCF::getSession()->needsReauthentication(),
            'linkReauthenticationLink' => $this->getReauthenticationLink('link'),
            'createReauthenticationLink' => $this->getReauthenticationLink('create'),
            'openDialog' => $this->openDialog,
        ]);
    }

    /**
     * Returns the url of this page that opens the given dialog.
     */
    private function getDialogUrl(string $dialog): string
    {
        return LinkHandler::getInstance()->getControllerLink(static::class, [], $dialog . '=1');
    }

    private function getReauthenticationLink(string $dialog): string
    {
        return LinkHandler::getInstance()->getLink('Reauthentication', ['url' => $this->getDialogUrl($dialog)]);
    }

    #[\Override]
    public function show()
    {
        UserMenu::getInstance()->setActiveMenuItem('wcf.user.menu.profile.linkedAccounts');

        parent::show();
    }
}
