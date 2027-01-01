<?php

namespace wcf\system\user;

use wcf\action\NotificationConfirmAction;
use wcf\form\AccountSwitcherMultifactorForm;
use wcf\data\user\User;
use wcf\data\user\UserProfile;
use wcf\event\user\authentication\UserLoggedIn;
use wcf\page\ConversationListPage;
use wcf\page\ConversationPage;
use wcf\page\NotificationListPage;
use wcf\system\cache\runtime\UserProfileRuntimeCache;
use wcf\system\conversation\ConversationHandler;
use wcf\system\database\util\PreparedStatementConditionBuilder;
use wcf\system\event\EventHandler;
use wcf\system\exception\NamedUserException;
use wcf\system\request\LinkHandler;
use wcf\system\SingletonFactory;
use wcf\system\user\authentication\configuration\UserAuthenticationConfigurationFactory;
use wcf\system\user\storage\UserStorageHandler;
use wcf\system\WCF;
use wcf\util\HtmlString;

/**
 * Manages linked accounts and switching between them.
 *
 * Linked accounts form a group: linking A with B and B with C puts all three
 * accounts into the same group, therefore A can switch to C (and vice versa)
 * without any further link. Linking two accounts that already belong to
 * different groups merges both groups.
 *
 * @license GNU Lesser General Public License <http://opensource.org/licenses/lgpl-license.php>
 */
final class LinkedAccountHandler extends SingletonFactory
{
    /**
     * Session variable holding a switch or link that waits for the multi-factor
     * authentication of the other account.
     */
    private const PENDING_AUTHENTICATION_KEY = 'accountSwitcherPendingAuthentication';

    /**
     * Seconds a pending multi-factor authentication stays valid.
     */
    private const PENDING_AUTHENTICATION_LIFETIME = 10 * 60;

    /**
     * Group members of each account, including the account itself.
     *
     * @var array<int, array<int, array{showOrder: int, isMainAccount: bool}>>
     */
    private array $groupMembers = [];

    /**
     * Returns true if the switcher is enabled and the active user may use it.
     */
    public function isAvailable(): bool
    {
        return MODULE_ACCOUNT_SWITCHER
            && WCF::getUser()->userID
            && WCF::getSession()->getPermission('user.profile.canSwitchAccounts');
    }

    /**
     * Returns true if the active user may create new accounts. They skip the
     * confirmation of the email address, but never the approval by an admin.
     */
    public function canCreateAccounts(): bool
    {
        return $this->isAvailable()
            && ACCOUNT_SWITCHER_ENABLE_CREATE
            && WCF::getSession()->getPermission('user.profile.canCreateLinkedAccounts')
            && UserAuthenticationConfigurationFactory::getInstance()->getConfigration()->canRegister
            && !((int)\REGISTER_ACTIVATION_METHOD & User::REGISTER_ACTIVATION_ADMIN);
    }

    /**
     * Returns true if the active user may choose a main account.
     */
    public function canSetMainAccount(): bool
    {
        return $this->isAvailable() && ACCOUNT_SWITCHER_ENABLE_MAIN_ACCOUNT;
    }

    /**
     * Returns true if the active user may change the order of their accounts.
     */
    public function canSort(): bool
    {
        return $this->isAvailable() && ACCOUNT_SWITCHER_ENABLE_SORTING;
    }

    /**
     * Returns true if no further account can be linked with the given user.
     */
    public function isLimitReached(int $userID): bool
    {
        return ACCOUNT_SWITCHER_MAX_ACCOUNTS
            && (\count($this->getGroupUserIDs($userID)) ?: 1) >= ACCOUNT_SWITCHER_MAX_ACCOUNTS;
    }

    /**
     * Returns the ids of all accounts linked with the given user, including
     * the user themselves. Returns an empty list for unlinked accounts.
     *
     * @return int[]
     */
    public function getGroupUserIDs(int $userID): array
    {
        return \array_keys($this->getGroupMembers($userID));
    }

    /**
     * @return array<int, array{showOrder: int, isMainAccount: bool}>
     */
    private function getGroupMembers(int $userID): array
    {
        if (!isset($this->groupMembers[$userID])) {
            $sql = "SELECT      other.userID, other.showOrder, other.isMainAccount
                    FROM        wcf1_account_switcher_member self
                    INNER JOIN  wcf1_account_switcher_member other
                    ON          other.groupID = self.groupID
                    WHERE       self.userID = ?";
            $statement = WCF::getDB()->prepare($sql);
            $statement->execute([$userID]);
            $members = [];
            while ($row = $statement->fetchArray()) {
                $members[(int)$row['userID']] = [
                    'showOrder' => (int)$row['showOrder'],
                    'isMainAccount' => (bool)$row['isMainAccount'],
                ];
            }

            // A group with a single member is a leftover of deleted accounts.
            if (\count($members) < 2) {
                $members = [];
            }

            foreach (\array_keys($members) ?: [$userID] as $memberID) {
                $this->groupMembers[$memberID] = $members;
            }
        }

        return $this->groupMembers[$userID];
    }

    /**
     * Returns the given account and all accounts linked with it in the order
     * chosen by the user. Accounts that were never sorted are sorted by name.
     *
     * @return UserProfile[]
     */
    public function getAccounts(int $userID): array
    {
        $members = $this->getGroupMembers($userID);
        $accounts = \array_filter(
            UserProfileRuntimeCache::getInstance()->getObjects(\array_keys($members) ?: [$userID])
        );
        \usort(
            $accounts,
            static fn(UserProfile $a, UserProfile $b) => ($members[$a->userID]['showOrder'] ?? 0) <=> ($members[$b->userID]['showOrder'] ?? 0)
                ?: \strnatcasecmp($a->username, $b->username)
        );

        return $accounts;
    }

    /**
     * Returns the accounts the given user can switch to.
     *
     * @return UserProfile[]
     */
    public function getLinkedAccounts(int $userID): array
    {
        return \array_values(\array_filter(
            $this->getAccounts($userID),
            static fn(UserProfile $account) => $account->userID !== $userID
        ));
    }

    /**
     * Returns the id of the main account of the group of the given user.
     */
    public function getMainAccountID(int $userID): ?int
    {
        foreach ($this->getGroupMembers($userID) as $memberID => $member) {
            if ($member['isMainAccount']) {
                return $memberID;
            }
        }

        return null;
    }

    /**
     * Returns the id of the main account that is shown to users. The choice is
     * kept while the feature is disabled.
     */
    public function getVisibleMainAccountID(int $userID): ?int
    {
        return ACCOUNT_SWITCHER_ENABLE_MAIN_ACCOUNT ? $this->getMainAccountID($userID) : null;
    }

    /**
     * Makes an account the main account of its group and moves it to the top.
     */
    public function setMainAccount(int $userID): void
    {
        WCF::getDB()->beginTransaction();
        $this->lockGroups();
        $userIDs = $this->getSortedUserIDs($userID);
        if (\count($userIDs) > 1) {
            $this->saveGroupSettings([$userID, ...\array_diff($userIDs, [$userID])], $userID);
        }
        WCF::getDB()->commitTransaction();

        $this->groupMembers = [];
    }

    /**
     * Saves the order of the accounts linked with the given user. Other accounts
     * are ignored, missing ones are moved to the end.
     *
     * @param int[] $sortedUserIDs
     */
    public function setShowOrder(int $userID, array $sortedUserIDs): void
    {
        WCF::getDB()->beginTransaction();
        $this->lockGroups();
        $userIDs = $this->getSortedUserIDs($userID);
        if (\count($userIDs) > 1) {
            $this->saveGroupSettings(
                \array_unique([...\array_intersect($sortedUserIDs, $userIDs), ...$userIDs]),
                $this->getMainAccountID($userID)
            );
        }
        WCF::getDB()->commitTransaction();

        $this->groupMembers = [];
    }

    /**
     * @return int[]
     */
    private function getSortedUserIDs(int $userID): array
    {
        return \array_map(static fn(UserProfile $account) => $account->userID, $this->getAccounts($userID));
    }

    /**
     * @param int[] $sortedUserIDs
     */
    private function saveGroupSettings(array $sortedUserIDs, ?int $mainUserID): void
    {
        $sql = "UPDATE  wcf1_account_switcher_member
                SET     showOrder = ?,
                        isMainAccount = ?
                WHERE   userID = ?";
        $statement = WCF::getDB()->prepare($sql);
        foreach (\array_values($sortedUserIDs) as $index => $userID) {
            $statement->execute([$index + 1, $userID === $mainUserID ? 1 : 0, $userID]);
        }
    }

    /**
     * Returns true if both accounts belong to the same group.
     */
    public function isLinked(int $userID, int $otherUserID): bool
    {
        return $userID !== $otherUserID
            && \in_array($otherUserID, $this->getGroupUserIDs($userID), true);
    }

    /**
     * Returns the time the given account joined its group.
     *
     * @param int[] $userIDs
     * @return array<int, int>
     */
    public function getLinkTimes(array $userIDs): array
    {
        if ($userIDs === []) {
            return [];
        }

        $conditions = new PreparedStatementConditionBuilder();
        $conditions->add('userID IN (?)', [$userIDs]);
        $sql = "SELECT  userID, time
                FROM    wcf1_account_switcher_member
                {$conditions}";
        $statement = WCF::getDB()->prepare($sql);
        $statement->execute($conditions->getParameters());

        return \array_map('intval', $statement->fetchMap('userID', 'time'));
    }

    /**
     * Returns the reason why the given accounts cannot be linked or `null` if
     * they can. The reason is the suffix of the phrase
     * `wcf.accountSwitcher.link.error.*`.
     */
    public function getLinkError(User $user, User $target): ?string
    {
        if ($user->userID === $target->userID) {
            return 'self';
        }
        if ($this->isLinked($user->userID, $target->userID)) {
            return 'alreadyLinked';
        }
        if ($target->banned) {
            return 'banned';
        }
        if (!(new UserProfile($target))->getPermission('user.profile.canSwitchAccounts')) {
            return 'notPermitted';
        }

        $limit = ACCOUNT_SWITCHER_MAX_ACCOUNTS;
        if ($limit) {
            $size = \count($this->getGroupUserIDs($user->userID)) ?: 1;
            $otherSize = \count($this->getGroupUserIDs($target->userID)) ?: 1;
            if ($size + $otherSize > $limit) {
                return 'limit';
            }
        }

        return null;
    }

    /**
     * Links both accounts, merging their groups if necessary.
     */
    public function link(User $user, User $target): void
    {
        WCF::getDB()->beginTransaction();
        try {
            $this->lockGroups();

            $error = $this->getLinkError($user, $target);
            if ($error !== null) {
                throw new NamedUserException(HtmlString::fromSafeHtml(
                    WCF::getLanguage()->getDynamicVariable('wcf.accountSwitcher.link.error.' . $error, [
                        'limit' => ACCOUNT_SWITCHER_MAX_ACCOUNTS,
                    ])
                ));
            }

            // New accounts are appended, the main account of the active user takes precedence.
            $sortedUserIDs = [
                ...$this->getSortedUserIDs($user->userID),
                ...$this->getSortedUserIDs($target->userID),
            ];
            $mainUserID = $this->getMainAccountID($user->userID) ?? $this->getMainAccountID($target->userID);

            $groupIDs = $this->getGroupIDs([$user->userID, $target->userID]);
            $groupID = $groupIDs[$user->userID] ?? $groupIDs[$target->userID] ?? null;
            if ($groupID === null) {
                $sql = "INSERT INTO wcf1_account_switcher_group (time) VALUES (?)";
                $statement = WCF::getDB()->prepare($sql);
                $statement->execute([TIME_NOW]);
                $groupID = (int)WCF::getDB()->getInsertID('wcf1_account_switcher_group', 'groupID');
            }

            // Merge the other group into this one, keeping the original link times.
            foreach ($groupIDs as $otherGroupID) {
                if ($otherGroupID !== $groupID) {
                    $sql = "UPDATE  wcf1_account_switcher_member
                            SET     groupID = ?
                            WHERE   groupID = ?";
                    $statement = WCF::getDB()->prepare($sql);
                    $statement->execute([$groupID, $otherGroupID]);
                }
            }

            $sql = "INSERT IGNORE INTO  wcf1_account_switcher_member
                                        (userID, groupID, time)
                    VALUES              (?, ?, ?)";
            $statement = WCF::getDB()->prepare($sql);
            foreach ([$user->userID, $target->userID] as $userID) {
                if (!isset($groupIDs[$userID])) {
                    $statement->execute([$userID, $groupID, TIME_NOW]);
                }
            }

            $this->saveGroupSettings($sortedUserIDs, $mainUserID);
            $this->deleteEmptyGroups();

            WCF::getDB()->commitTransaction();
        } catch (\Throwable $e) {
            WCF::getDB()->rollBackTransaction();

            throw $e;
        }

        $this->groupMembers = [];
    }

    /**
     * Removes the given account from its group. The remaining accounts stay
     * linked with each other.
     */
    public function unlink(int $userID): void
    {
        WCF::getDB()->beginTransaction();
        $this->lockGroups();
        $groupUserIDs = $this->getGroupUserIDs($userID);

        $sql = "DELETE FROM wcf1_account_switcher_member
                WHERE       userID = ?";
        $statement = WCF::getDB()->prepare($sql);
        $statement->execute([$userID]);

        // A single remaining account is not linked with anything anymore.
        $remaining = \array_values(\array_diff($groupUserIDs, [$userID]));
        if (\count($remaining) === 1) {
            $statement->execute([$remaining[0]]);
        }

        $this->deleteEmptyGroups();
        WCF::getDB()->commitTransaction();

        $this->groupMembers = [];
    }

    /**
     * Returns the reason why the active user cannot switch to the given account
     * or `null` if they can. The reason is the suffix of the phrase
     * `wcf.accountSwitcher.switch.error.*`.
     */
    public function getSwitchError(User $target): ?string
    {
        if (!$target->userID || !$this->isLinked(WCF::getUser()->userID, $target->userID)) {
            return 'notLinked';
        }
        if ($target->banned) {
            return 'banned';
        }
        if (!(new UserProfile($target))->getPermission('user.profile.canSwitchAccounts')) {
            return 'notPermitted';
        }

        return null;
    }

    /**
     * Logs the active user into the given account. Accounts with multi-factor
     * authentication require the authentication first, the url of the
     * authentication form is returned in this case.
     */
    public function switchTo(User $target, string $returnUrl): ?string
    {
        if ($target->multifactorActive) {
            return $this->startMultifactorAuthentication($target, false, $returnUrl);
        }

        $this->changeUser($target);

        return null;
    }

    /**
     * Changes the active user without any further checks.
     */
    public function changeUser(User $target): void
    {
        WCF::getSession()->changeUser($target);
        EventHandler::getInstance()->fire(new UserLoggedIn($target));
    }

    /**
     * Asks for the multi-factor authentication of the given account before
     * switching to it or linking it. The active user stays logged in until the
     * authentication succeeded. Returns the url of the authentication form.
     */
    public function startMultifactorAuthentication(User $target, bool $link, string $returnUrl): string
    {
        WCF::getSession()->register(self::PENDING_AUTHENTICATION_KEY, [
            'userID' => WCF::getUser()->userID,
            'targetUserID' => $target->userID,
            'link' => $link,
            'returnUrl' => $returnUrl,
            'expires' => TIME_NOW + self::PENDING_AUTHENTICATION_LIFETIME,
        ]);

        return LinkHandler::getInstance()->getControllerLink(AccountSwitcherMultifactorForm::class);
    }

    /**
     * Returns the pending multi-factor authentication of the active user.
     *
     * @return ?array{target: User, link: bool, returnUrl: string}
     */
    public function getPendingAuthentication(): ?array
    {
        $data = WCF::getSession()->getVar(self::PENDING_AUTHENTICATION_KEY);
        if (
            !\is_array($data)
            || $data['expires'] < TIME_NOW
            || $data['userID'] !== WCF::getUser()->userID
        ) {
            return null;
        }

        $target = new User($data['targetUserID']);
        if (!$target->userID) {
            return null;
        }

        return [
            'target' => $target,
            'link' => $data['link'],
            'returnUrl' => $data['returnUrl'],
        ];
    }

    public function clearPendingAuthentication(): void
    {
        WCF::getSession()->unregister(self::PENDING_AUTHENTICATION_KEY);
    }

    /**
     * Returns the number of unread notifications and conversations of each account,
     * or zero if they should not be shown.
     *
     * @param int[] $userIDs
     * @return array<int, array{notifications: int, conversations: int}>
     */
    public function getUnreadCounts(array $userIDs): array
    {
        $counts = [];
        foreach ($userIDs as $userID) {
            $counts[$userID] = ['notifications' => 0, 'conversations' => 0];
        }
        if ($userIDs === [] || !ACCOUNT_SWITCHER_ENABLE_UNREAD) {
            return $counts;
        }

        $conditions = new PreparedStatementConditionBuilder();
        $conditions->add('userID IN (?)', [$userIDs]);
        $conditions->add('confirmTime = ?', [0]);
        $sql = "SELECT      userID, COUNT(*) AS count
                FROM        wcf1_user_notification
                {$conditions}
                GROUP BY    userID";
        $statement = WCF::getDB()->prepare($sql);
        $statement->execute($conditions->getParameters());
        foreach ($statement->fetchMap('userID', 'count') as $userID => $count) {
            $counts[$userID]['notifications'] = (int)$count;
        }

        if ($this->hasConversations()) {
            foreach ($userIDs as $userID) {
                $counts[$userID]['conversations'] = ConversationHandler::getInstance()
                    ->getUnreadConversationCount($userID);
            }
        }

        return $counts;
    }

    /**
     * Returns the url that shows the unread notifications or conversations of
     * the given account. A single unread item is opened directly.
     *
     * @param 'notifications'|'conversations' $type
     */
    public function getUnreadUrl(int $userID, string $type): string
    {
        if ($type === 'conversations') {
            if (!$this->hasConversations()) {
                return LinkHandler::getInstance()->getLink();
            }

            $sql = "SELECT      conversation.conversationID
                    FROM        wcf1_conversation_to_user conversation_to_user
                    INNER JOIN  wcf1_conversation conversation
                    ON          conversation.conversationID = conversation_to_user.conversationID
                    WHERE       conversation_to_user.participantID = ?
                            AND conversation_to_user.hideConversation = 0
                            AND conversation_to_user.lastVisitTime < conversation.lastPostTime
                            AND conversation_to_user.leftAt = 0";
            [$controller, $listController] = [ConversationPage::class, ConversationListPage::class];
            $parameters = ['action' => 'firstNew'];
        } else {
            $sql = "SELECT  notificationID
                    FROM    wcf1_user_notification
                    WHERE   userID = ?
                        AND confirmTime = 0";
            [$controller, $listController] = [NotificationConfirmAction::class, NotificationListPage::class];
            $parameters = [];
        }

        $statement = WCF::getDB()->prepare($sql, 2);
        $statement->execute([$userID]);
        $objectIDs = $statement->fetchAll(\PDO::FETCH_COLUMN);
        if (\count($objectIDs) === 1) {
            return LinkHandler::getInstance()->getControllerLink($controller, ['id' => $objectIDs[0], ...$parameters]);
        }

        return LinkHandler::getInstance()->getControllerLink($listController);
    }

    /**
     * Returns the total number of unread items of all accounts linked with the
     * active user, excluding the active account.
     */
    public function getUnreadCountOfOtherAccounts(): int
    {
        $userIDs = \array_values(\array_diff(
            $this->getGroupUserIDs(WCF::getUser()->userID),
            [WCF::getUser()->userID]
        ));

        $total = 0;
        foreach ($this->getUnreadCounts($userIDs) as $count) {
            $total += $count['notifications'] + $count['conversations'];
        }

        return $total;
    }

    /**
     * Marks the notifications of all accounts linked with the given user as
     * read, excluding the user themselves.
     */
    public function markLinkedNotificationsAsRead(int $userID): void
    {
        $userIDs = \array_values(\array_diff($this->getGroupUserIDs($userID), [$userID]));
        if ($userIDs === []) {
            return;
        }

        // Find the ids first and update by primary key, just like the core does,
        // to avoid deadlocks with new notifications.
        $conditions = new PreparedStatementConditionBuilder();
        $conditions->add('userID IN (?)', [$userIDs]);
        $conditions->add('confirmTime = ?', [0]);
        $sql = "SELECT  notificationID
                FROM    wcf1_user_notification
                {$conditions}";
        $statement = WCF::getDB()->prepare($sql);
        $statement->execute($conditions->getParameters());

        foreach (\array_chunk($statement->fetchAll(\PDO::FETCH_COLUMN), 1000) as $notificationIDs) {
            $conditions = new PreparedStatementConditionBuilder();
            $conditions->add('notificationID IN (?)', [$notificationIDs]);
            $sql = "UPDATE  wcf1_user_notification
                    SET     confirmTime = ?
                    {$conditions}";
            $statement = WCF::getDB()->prepare($sql);
            $statement->execute([TIME_NOW, ...$conditions->getParameters()]);
        }

        UserStorageHandler::getInstance()->reset($userIDs, 'userNotificationCount');
    }

    private function hasConversations(): bool
    {
        return \defined('MODULE_CONVERSATION')
            && MODULE_CONVERSATION
            && \class_exists(ConversationHandler::class);
    }

    /**
     * Serializes all changes to groups until the end of the transaction and
     * discards the members read before. Accounts without a link have no row of
     * their own to lock, therefore the row of this package is used.
     *
     * Must be the first query of the transaction, later reads would otherwise
     * use a snapshot that is older than the lock.
     */
    private function lockGroups(): void
    {
        $sql = "SELECT  packageID
                FROM    wcf1_package
                WHERE   package = ?
                FOR UPDATE";
        $statement = WCF::getDB()->prepare($sql);
        $statement->execute(['com.tinsever.wcf.accountSwitcher']);

        $this->groupMembers = [];
    }

    /**
     * @param int[] $userIDs
     * @return array<int, int>
     */
    private function getGroupIDs(array $userIDs): array
    {
        $conditions = new PreparedStatementConditionBuilder();
        $conditions->add('userID IN (?)', [$userIDs]);
        $sql = "SELECT  userID, groupID
                FROM    wcf1_account_switcher_member
                {$conditions}
                FOR UPDATE";
        $statement = WCF::getDB()->prepare($sql);
        $statement->execute($conditions->getParameters());

        return \array_map('intval', $statement->fetchMap('userID', 'groupID'));
    }

    private function deleteEmptyGroups(): void
    {
        $sql = "DELETE FROM wcf1_account_switcher_group
                WHERE       groupID NOT IN (
                                SELECT  groupID
                                FROM    wcf1_account_switcher_member
                            )";
        WCF::getDB()->prepare($sql)->execute();
    }
}
