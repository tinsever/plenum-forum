<?php

/**
 * Runs each scenario in a fresh WSC request. Use a disposable developer
 * installation with no threads, e.g. via scripts/check-integration.sh.
 */
use forum\data\board\BoardEditor;
use wcf\data\user\User;
use wcf\system\cache\builder\LabelCacheBuilder;
use wcf\system\cache\eager\LanguageCache;
use wcf\system\user\storage\UserStorageHandler;
use wcf\system\WCF;

if (PHP_SAPI !== 'cli' || empty($argv[1])) {
    exit(1);
}
$core = realpath($argv[1]);
$www = realpath(__DIR__ . '/../dev/www');
if (!$core || !$www || dirname($core) !== $www || !str_starts_with(basename($core), 'unreadcheck')) {
    throw new RuntimeException('Use a disposable unreadcheck* installation under dev/www.');
}
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['QUERY_STRING'] = '';
$_SERVER['REQUEST_URI'] = '/' . basename($core) . '/';
$_SERVER['SCRIPT_NAME'] = $_SERVER['REQUEST_URI'] . 'index.php';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
if (($argv[2] ?? '') === 'merge') {
    define('FORUM_POST_MERGE_DOUBLE_POSTS', 10);
}
if (($argv[2] ?? '') === 'mod-delete') {
    define('FORUM_TRASH_LIFETIME', 30);
}
if (str_starts_with($argv[2] ?? '', 'link-')) {
    define('ACCOUNT_SWITCHER_MAX_ACCOUNTS', 3);
}
if (($argv[2] ?? '') === 'switches') {
    foreach (['UNREAD', 'WRITE_AS', 'CREATE', 'MAIN_ACCOUNT', 'SORTING'] as $option) {
        define("ACCOUNT_SWITCHER_ENABLE_$option", 0);
    }
}
require $core . '/global.php';
require __DIR__ . '/tests/unread-state.php';

function expectSame(mixed $expected, mixed $actual, string $message): void
{
    $GLOBALS['checks']++;
    if ($expected !== $actual) {
        $GLOBALS['failures']++;
        fprintf(STDERR, "FAIL: %s (expected %s, got %s)\n", $message, json_encode($expected), json_encode($actual));
    }
}

function runRequest(string $scenario): void
{
    $process = proc_open([PHP_BINARY, __FILE__, $GLOBALS['core'], $scenario], [STDIN, STDOUT, STDERR], $pipes);
    if (!$process || proc_close($process) !== 0) {
        throw new RuntimeException("Failed unread scenario: $scenario");
    }
}

function signIn(string $name): void
{
    $user = User::getUserByUsername($name);
    if (!$user->userID) {
        throw new RuntimeException("Missing developer account: $name");
    }
    WCF::getSession()->changeUser($user, true);
}

function prepareUnreadChecks(): void
{
    $db = WCF::getDB();
    $statement = $db->prepare('SELECT COUNT(*) FROM forum1_thread');
    $statement->execute();
    if ($statement->fetchSingleColumn()) {
        throw new RuntimeException('Use a fresh install without existing threads.');
    }

    $db->prepare("UPDATE wcf1_user SET registrationDate = ? WHERE username IN ('alice', 'bob', 'dev')")
        ->execute([TIME_NOW - 86400]);
    $db->prepare('UPDATE wcf1_language SET hasContent = 1')->execute();
    (new LanguageCache())->rebuild();

    // The overlap and link-limit tests commit their changes. All other cases run first.
    foreach (['guest', 'visibility', 'visits', 'expiry', 'menu', 'boards', 'posts', 'merge', 'notifications', 'linked', 'account-order', 'unread-urls', 'write-as', 'switches', 'actions', 'quick-reply', 'rss', 'mod-threads', 'mod-posts', 'mod-delete', 'permissions', 'hidden-boards', 'hidden-content', 'mod-endpoints', 'mod-dialogs', 'untrusted', 'indirect', 'access-links', 'meta-tags', 'structured-data', 'preview-image', 'overlap', 'after', 'link-limit'] as $case) {
        runRequest($case);
    }
}

function runUnreadChecks(string $scenario): void
{
    $db = WCF::getDB();
    if (in_array($scenario, ['overlap', 'mark-all', 'after'], true)) {
        signIn('alice');
        checkOverlappingRequests($scenario);
        return;
    }
    if (str_starts_with($scenario, 'link-')) {
        require __DIR__ . '/tests/link-limit.php';
        checkLinkLimit($scenario);
        return;
    }

    $db->beginTransaction();
    try {
        if ($scenario === 'expiry') {
            $db->prepare("UPDATE wcf1_user SET registrationDate = ? WHERE username = 'alice'")
                ->execute([TIME_NOW - 40 * 86400]);
        }
        if ($scenario !== 'guest') {
            signIn('alice');
        }
        switch ($scenario) {
            case 'guest':
                checkGuest();
                break;
            case 'visibility':
                checkVisibility();
                break;
            case 'visits':
                checkVisits();
                break;
            case 'expiry':
                checkExpiry();
                break;
            case 'menu':
                require __DIR__ . '/tests/unread-menu.php';
                checkUnreadMenu();
                break;
            case 'boards':
                require __DIR__ . '/tests/unread-boards.php';
                checkBoardPreviews();
                break;
            case 'posts':
                require __DIR__ . '/tests/unread-posts.php';
                checkConcurrentPosts();
                break;
            case 'merge':
                require __DIR__ . '/tests/unread-posts.php';
                checkMergedPosts();
                break;
            case 'notifications':
                require __DIR__ . '/tests/unread-notifications.php';
                checkReadNotifications();
                break;
            case 'linked':
                require __DIR__ . '/tests/linked-notifications.php';
                checkLinkedNotifications();
                break;
            case 'account-order':
                require __DIR__ . '/tests/write-as.php';
                checkAccountOrder();
                break;
            case 'unread-urls':
                require __DIR__ . '/tests/write-as.php';
                checkUnreadUrls();
                break;
            case 'write-as':
                require __DIR__ . '/tests/write-as.php';
                checkWriteAs();
                break;
            case 'switches':
                require __DIR__ . '/tests/write-as.php';
                checkSwitches();
                break;
            case 'actions':
                require __DIR__ . '/tests/post-actions.php';
                checkActionAuthorization();
                break;
            case 'quick-reply':
                require __DIR__ . '/tests/post-actions.php';
                checkQuickReplyParameters();
                break;
            case 'rss':
                require __DIR__ . '/tests/rss-limits.php';
                checkRssLimits();
                break;
            case 'mod-threads':
                require __DIR__ . '/tests/moderation-state.php';
                checkThreadModeration();
                break;
            case 'mod-posts':
                require __DIR__ . '/tests/moderation-state.php';
                checkPostModeration();
                break;
            case 'mod-delete':
                require __DIR__ . '/tests/moderation-state.php';
                checkPermanentDeletion();
                break;
            case 'permissions':
                require __DIR__ . '/tests/permissions.php';
                checkPermissionResolution();
                break;
            case 'hidden-boards':
                require __DIR__ . '/tests/permissions.php';
                checkHiddenBoards();
                break;
            case 'hidden-content':
                require __DIR__ . '/tests/permissions.php';
                checkHiddenContent();
                break;
            case 'mod-endpoints':
                require __DIR__ . '/tests/permissions.php';
                checkModerationEndpoints();
                break;
            case 'mod-dialogs':
                require __DIR__ . '/tests/permissions.php';
                checkModerationDialogs();
                break;
            case 'untrusted':
                require __DIR__ . '/tests/untrusted-content.php';
                checkUntrustedContent();
                break;
            case 'indirect':
                require __DIR__ . '/tests/untrusted-content.php';
                checkIndirectPermissions();
                break;
            case 'access-links':
                require __DIR__ . '/tests/untrusted-content.php';
                checkLinkedAccountAccess();
                break;
            case 'meta-tags':
                require __DIR__ . '/tests/meta-tags.php';
                checkMetaTags();
                break;
            case 'structured-data':
                require __DIR__ . '/tests/structured-data.php';
                checkStructuredData();
                break;
            case 'preview-image':
                require __DIR__ . '/tests/preview-image.php';
                checkPreviewImage();
                break;
            default:
                throw new RuntimeException("Unknown scenario: $scenario");
        }
    } finally {
        // Flush deferred writes before rollback so no fixture survives shutdown.
        UserStorageHandler::getInstance()->shutdown();
        $db->rollBackTransaction();
        BoardEditor::resetCache();
        LabelCacheBuilder::getInstance()->reset();
    }
}

$checks = $failures = 0;
$finished = false;
// A redirect ends the process, the remaining checks would be missing silently.
register_shutdown_function(static function (): void {
    if (!$GLOBALS['finished']) {
        fwrite(STDERR, "The scenario was aborted.\n");
        exit(1);
    }
});
try {
    $db = WCF::getDB();
    $statement = $db->prepare('SELECT DATABASE()');
    $statement->execute();
    if ($statement->fetchSingleColumn() !== basename($core) || !ENABLE_DEVELOPER_TOOLS) {
        throw new RuntimeException('Expected an isolated developer database matching the install directory.');
    }

    if (isset($argv[2])) {
        runUnreadChecks($argv[2]);
        echo "Unread {$argv[2]}: $checks checks, $failures failures.\n";
    } else {
        prepareUnreadChecks();
        echo "All unread scenarios passed.\n";
    }
} catch (Throwable $e) {
    fwrite(STDERR, $e . "\n");
    exit(1);
}
$finished = true;
exit($failures ? 1 : 0);
