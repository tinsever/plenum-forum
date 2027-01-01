<?php

namespace wcf\system\user;

use wcf\data\user\User;
use wcf\data\user\UserProfile;
use wcf\system\database\util\PreparedStatementConditionBuilder;
use wcf\system\SingletonFactory;
use wcf\system\WCF;

/**
 * Lets users write a message with one of their linked accounts without
 * switching to it. The account is the active user for the rest of the request
 * only, so that its own permissions and limits apply. The session is not
 * changed.
 *
 * @license GNU Lesser General Public License <http://opensource.org/licenses/lgpl-license.php>
 */
final class WriteAsHandler extends SingletonFactory
{
    /**
     * Name of the request parameter with the id of the selected account.
     */
    public const PARAMETER_NAME = 'writeAsUserID';

    private ?User $originalUser = null;

    private function isAvailable(): bool
    {
        return ACCOUNT_SWITCHER_ENABLE_WRITE_AS && LinkedAccountHandler::getInstance()->isAvailable();
    }

    /**
     * Returns the accounts the active user can write with, including their own.
     * The list is empty if there is nothing to choose from.
     *
     * @param \Closure(User): bool $canWrite checks the permissions of a linked account
     * @return UserProfile[]
     */
    public function getAccounts(\Closure $canWrite): array
    {
        if (!$this->isAvailable()) {
            return [];
        }

        $accounts = \array_values(\array_filter(
            LinkedAccountHandler::getInstance()->getAccounts(WCF::getUser()->userID),
            fn(UserProfile $account) => $account->userID === WCF::getUser()->userID
                || ($this->getError($account->getDecoratedObject()) === null && $canWrite($account->getDecoratedObject()))
        ));

        return \count($accounts) > 1 ? $accounts : [];
    }

    /**
     * Returns the reason why the active user cannot write with the given account
     * or `null` if they can. The reason is the suffix of the phrase
     * `wcf.accountSwitcher.switch.error.*`.
     */
    public function getError(User $target): ?string
    {
        if (!$this->isAvailable()) {
            return 'notPermitted';
        }

        $error = LinkedAccountHandler::getInstance()->getSwitchError($target);
        if ($error === null && $target->multifactorActive) {
            return 'multifactor';
        }

        return $error;
    }

    /**
     * Makes the given account the active user for this request. Returns the
     * reason if this is not possible, see `getError()`.
     */
    public function start(int $userID): ?string
    {
        if ($userID === WCF::getUser()->userID) {
            return null;
        }

        $target = new User($userID);
        $error = $this->getError($target);
        if ($error !== null) {
            return $error;
        }

        // The profile handler reads the active user only once. Load it now, the
        // page would otherwise show the other account if the form has an error.
        UserProfileHandler::getInstance();

        $this->originalUser = WCF::getUser();
        WCF::getSession()->changeUser($target, true);

        return null;
    }

    public function isActive(): bool
    {
        return $this->originalUser !== null;
    }

    /**
     * Restores the user who sent the request.
     */
    public function stop(): void
    {
        if ($this->originalUser !== null) {
            WCF::getSession()->changeUser($this->originalUser, true);
            $this->originalUser = null;
        }
    }

    /**
     * Hands over the attachments that were uploaded for the message. WSC only
     * accepts temporary attachments of the author.
     *
     * @param string[] $tmpHashes
     */
    public function transferAttachments(array $tmpHashes): void
    {
        $tmpHashes = \array_filter($tmpHashes, static fn(string $tmpHash) => \trim($tmpHash) !== '');
        if ($this->originalUser === null || $tmpHashes === []) {
            return;
        }

        $conditions = new PreparedStatementConditionBuilder();
        $conditions->add('tmpHash IN (?)', [\array_values($tmpHashes)]);
        $conditions->add('userID = ?', [$this->originalUser->userID]);
        $conditions->add('(objectID IS NULL OR objectID = 0)');
        $sql = "UPDATE  wcf1_attachment
                SET     userID = ?
                {$conditions}";
        $statement = WCF::getDB()->prepare($sql);
        $statement->execute([WCF::getUser()->userID, ...$conditions->getParameters()]);
    }
}
