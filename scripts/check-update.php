<?php

/**
 * Adds data to an old release, and checks it after the package updates. Use
 * disposable installations, e.g. via scripts/check-integration.sh.
 *
 *   check-update.php CORE_DIR seed       after installing the old forum
 *   check-update.php CORE_DIR snapshot   after installing the old account switcher
 *   check-update.php CORE_DIR compare FRESH_CORE_DIR STEP
 *                                        after updating to build/packages/STEP
 */
use forum\data\board\Board;
use forum\data\board\BoardCache;
use forum\data\board\BoardEditor;
use forum\data\post\PostAction;
use forum\data\thread\Thread;
use forum\data\thread\ThreadAction;
use wcf\data\option\OptionEditor;
use wcf\data\user\User;
use wcf\system\acl\ACLHandler;
use wcf\system\package\PackageArchive;
use wcf\system\WCF;

const PACKAGES = ['com.tinsever.forum', 'com.tinsever.wcf.accountSwitcher'];
// Kept on purpose: the account switcher takes the links over when it is installed after the forum update.
const LEGACY_TABLES = ['forum1_account_group', 'forum1_account_group_member'];

if (PHP_SAPI !== 'cli' || empty($argv[2])) {
    exit(1);
}
$core = realpath($argv[1]);
$www = realpath(__DIR__ . '/../dev/www');
if (!$core || !$www || dirname($core) !== $www || !str_starts_with(basename($core), 'updatecheck')) {
    throw new RuntimeException('Use a disposable updatecheck* installation under dev/www.');
}
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['QUERY_STRING'] = '';
$_SERVER['REQUEST_URI'] = '/' . basename($core) . '/';
$_SERVER['SCRIPT_NAME'] = $_SERVER['REQUEST_URI'] . 'index.php';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require $core . '/global.php';

function expect(bool $condition, string $message): void
{
    if (!$condition) {
        $GLOBALS['failures']++;
        fwrite(STDERR, "FAIL: $message\n");
    }
}

/** Expects two sets of keyed values to be equal, and names each difference. */
function expectEqual(array $expected, array $actual, string $message): void
{
    foreach ($expected as $key => $value) {
        if (!array_key_exists($key, $actual)) {
            expect(false, "$message: missing $key");
        } elseif ($actual[$key] !== $value) {
            expect(false, "$message: $key is " . json_encode($actual[$key]) . ', expected ' . json_encode($value));
        }
    }
    foreach (array_diff_key($actual, $expected) as $key => $value) {
        expect(false, "$message: unexpected $key");
    }
}

function query(string $sql, array $parameters = []): array
{
    $statement = WCF::getDB()->prepare($sql);
    $statement->execute($parameters);

    return $statement->fetchAll(PDO::FETCH_ASSOC);
}

function seed(): void
{
    $alice = User::getUserByUsername('alice');
    $bob = User::getUserByUsername('bob');
    WCF::getSession()->changeUser($alice, true);

    $category = BoardEditor::create(['title' => 'Update category', 'boardType' => 1]);
    $public = BoardEditor::create([
        'title' => 'Update board', 'description' => 'Kept description', 'parentID' => $category->boardID,
        'enableBestAnswer' => 1, 'postsPerPage' => 5, 'sortField' => 'topic',
    ]);
    $hidden = BoardEditor::create(['title' => 'Update hidden board', 'parentID' => $category->boardID]);
    query("INSERT INTO wcf1_acl_option_to_user (optionID, objectID, userID, optionValue)
           SELECT optionID, ?, ?, 0 FROM wcf1_acl_option WHERE objectTypeID = ? AND optionName = 'canViewBoard'", [
        $hidden->boardID, $bob->userID, ACLHandler::getInstance()->getObjectTypeID('com.tinsever.forum.board'),
    ]);
    BoardCache::getInstance()->reload();
    BoardEditor::resetCache();

    foreach (['Update thread' => [], 'Update closed thread' => ['isClosed' => 1, 'isSticky' => 1]] as $topic => $data) {
        $thread = (new ThreadAction([], 'create', [
            'data' => $data + [
                'boardID' => $public->boardID, 'topic' => $topic, 'userID' => $alice->userID, 'username' => 'alice', 'isDisabled' => 0,
            ],
            'postData' => ['message' => '<p>First post of ' . $topic . '</p>'],
        ]))->executeAction()['returnValues'];
        $post = (new PostAction([], 'create', ['data' => [
            'threadID' => $thread->threadID, 'userID' => $bob->userID, 'username' => 'bob', 'message' => '<p>Reply by bob</p>',
        ]]))->executeAction()['returnValues'];
        query('UPDATE forum1_thread SET bestAnswerPostID = ? WHERE threadID = ?', [$post->postID, $thread->threadID]);
    }
    query("INSERT INTO forum1_board_user_status (boardID, userID, status) VALUES (?, ?, 'watching')", [$public->boardID, $bob->userID]);

    // Settings that differ from the defaults. The last three are gone in later releases.
    $options = [
        'forum_threads_per_page' => 7, 'forum_post_merge_double_posts' => 3, 'forum_board_list_enable_stats' => 0,
        'forum_thread_moved_link_lifetime' => 5, 'forum_account_switcher_max_accounts' => 4,
        'forum_account_switcher_enable_search' => 0,
    ];
    foreach ($options as $name => $value) {
        query('UPDATE wcf1_option SET optionValue = ? WHERE optionName = ?', [$value, $name]);
    }
    OptionEditor::resetCache();
    query("UPDATE wcf1_user_group_option_value SET optionValue = 0 WHERE groupID = 3 AND optionID =
           (SELECT optionID FROM wcf1_user_group_option WHERE optionName = 'user.forum.canStartPoll')");

    // Beta 1 and 2 contained the account switcher.
    if (query("SHOW TABLES LIKE 'forum1_account_group'")) {
        linkAccounts('forum1_account_group', 'forum1_account_group_member');
    }
}

function linkAccounts(string $groupTable, string $memberTable): void
{
    query("INSERT INTO $groupTable (groupID, time) VALUES (1, ?)", [TIME_NOW]);
    query("INSERT INTO $memberTable (userID, groupID, time)
           SELECT userID, 1, ? FROM wcf1_user WHERE username IN ('alice', 'bob')", [TIME_NOW]);
}

/** Boards, threads, posts, links and settings. Page views change, so they are left out. */
function data(): array
{
    $data = [];
    $tables = array_column(query("SELECT TABLE_NAME AS name FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()
        AND (TABLE_NAME LIKE 'forum1\\_%' OR TABLE_NAME LIKE 'wcf1\\_account\\_switcher\\_%')"), 'name');
    foreach ($tables as $table) {
        $data[$table] = array_map(
            static fn (array $row) => array_diff_key($row, ['views' => 0, 'clicks' => 0]),
            query("SELECT * FROM $table ORDER BY 1, 2")
        );
    }
    $data['users'] = query('SELECT userID, username, forumPosts FROM wcf1_user ORDER BY userID');
    $data['options'] = array_column(query('SELECT optionName, optionValue FROM wcf1_option INNER JOIN wcf1_package USING (packageID)
        WHERE package IN (?, ?)', PACKAGES), 'optionValue', 'optionName');
    $data['permissions'] = array_column(query("SELECT CONCAT(optionName, ' of group ', groupID) AS name, value.optionValue
        FROM wcf1_user_group_option_value value INNER JOIN wcf1_user_group_option USING (optionID)"), 'optionValue', 'name');
    $data['board permissions'] = query('SELECT optionName, objectID, userID, optionValue
        FROM wcf1_acl_option_to_user INNER JOIN wcf1_acl_option USING (optionID) ORDER BY 1, 2, 3');

    return $data;
}

function snapshot(string $file): void
{
    if (!query("SHOW TABLES LIKE 'forum1_account_group'")) {
        linkAccounts('wcf1_account_switcher_group', 'wcf1_account_switcher_member');
        query("UPDATE wcf1_option SET optionValue = 4 WHERE optionName = 'account_switcher_max_accounts'");
        OptionEditor::resetCache();
    }
    $data = data();
    expect(count($data['forum1_thread']) === 2 && count($data['forum1_post']) === 4, 'Threads and posts exist before the update');
    expect(count($data['wcf1_account_switcher_member']) === 2, 'Linked accounts exist before the update');
    expect($data['options']['account_switcher_max_accounts'] === '4', 'The account limit is set before the update');
    file_put_contents($file, json_encode($data, JSON_THROW_ON_ERROR));
}

/** Rows and settings from before the update must be unchanged. Columns, options and tables may be added. */
function compareData(string $file, string $fresh): void
{
    $old = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
    $new = data();
    $current = array_column(query("SELECT optionName FROM $fresh.wcf1_option"), 'optionName', 'optionName');
    $old['options'] = array_intersect_key($old['options'], $current);
    $groupOptions = array_column(query("SELECT optionName FROM $fresh.wcf1_user_group_option"), 'optionName', 'optionName');
    $old['permissions'] = array_filter($old['permissions'], static fn ($name) => isset($groupOptions[strtok($name, ' ')]), ARRAY_FILTER_USE_KEY);
    foreach ($old as $name => $rows) {
        if (in_array($name, ['options', 'permissions'], true)) {
            expectEqual($rows, array_intersect_key($new[$name], $rows), $name);
            continue;
        }
        expect(count($rows) === count($new[$name] ?? []), "$name: number of rows changed");
        foreach ($rows as $index => $row) {
            expectEqual($row, array_intersect_key($new[$name][$index] ?? [], $row), "$name row $index");
        }
    }
}

/** Tables, columns, indices and foreign keys, without their order. */
function schema(string $database): array
{
    $schema = [];
    $queries = [
        'SELECT TABLE_NAME AS t, COLUMN_NAME AS c, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, COLLATION_NAME, EXTRA
         FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ?',
        "SELECT TABLE_NAME AS t, CONCAT('index ', INDEX_NAME, ' ', SEQ_IN_INDEX) AS c, COLUMN_NAME, NON_UNIQUE, INDEX_TYPE
         FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = ?",
        "SELECT k.TABLE_NAME AS t, CONCAT('key ', k.CONSTRAINT_NAME, ' ', k.ORDINAL_POSITION) AS c, k.COLUMN_NAME,
                k.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME, r.DELETE_RULE, r.UPDATE_RULE
         FROM information_schema.KEY_COLUMN_USAGE k INNER JOIN information_schema.REFERENTIAL_CONSTRAINTS r
         ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME AND r.TABLE_NAME = k.TABLE_NAME
         WHERE k.TABLE_SCHEMA = ?",
    ];
    foreach ($queries as $sql) {
        foreach (query($sql, [$database]) as $row) {
            if (!in_array($row['t'], LEGACY_TABLES, true)) {
                $schema["{$row['t']}.{$row['c']}"] = array_slice($row, 2);
            }
        }
    }

    return $schema;
}

/**
 * Everything the packages registered: options, phrases, templates, files, pages,
 * menu items and so on. Leaves out IDs, times and values that belong to the site.
 */
function registered(string $database): array
{
    $registered = [];
    $tables = array_column(query("SELECT TABLE_NAME AS name FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ?
        AND COLUMN_NAME = 'packageID' AND TABLE_NAME LIKE 'wcf1\\_%'", [$database]), 'name');
    $site = ['optionValue', 'showOrder', 'lastModificationTime', 'lastUpdateTime', 'lastUpdated', 'lastExec', 'nextExec', 'afterNextExec'];
    foreach (array_diff($tables, ['wcf1_package', 'wcf1_application']) as $table) {
        $rows = query("SELECT package.package AS _package, entry.* FROM $database.$table entry
            INNER JOIN $database.wcf1_package package ON package.packageID = entry.packageID
            WHERE package.package IN (?, ?)", PACKAGES);
        // Updates log the columns they add to a table of the package, a new table is logged as a whole.
        $ownTables = [];
        foreach ($rows as $row) {
            if (isset($row['sqlTable']) && $row['sqlColumn'] === '' && $row['sqlIndex'] === '') {
                $ownTables[$row['_package']][] = $row['sqlTable'];
            }
        }
        foreach ($rows as $row) {
            if (in_array($row['sqlTable'] ?? '', LEGACY_TABLES, true)) {
                continue;
            }
            if (($row['sqlColumn'] ?? '') !== '' && in_array($row['sqlTable'], $ownTables[$row['_package']] ?? [], true)) {
                continue;
            }
            $row = array_filter($row, static fn ($name) => !str_ends_with($name, 'ID') && !in_array($name, $site, true), ARRAY_FILTER_USE_KEY);
            if (isset($row['sha256'])) {
                $row['sha256'] = bin2hex($row['sha256']);
            }
            $key = "$table " . json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $registered[$key] = ($registered[$key] ?? 0) + 1;
        }
    }

    return $registered;
}

/** The files of the forum directory and all files the packages installed elsewhere. */
function installedFiles(string $directory, string $database): array
{
    $files = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$directory/forum", FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        $name = substr($file->getPathname(), strlen($directory) + 1);
        if ($name !== 'forum/config.inc.php' && !str_contains($name, '/templates/compiled/')) {
            $files[$name] = md5_file($file->getPathname());
        }
    }
    $log = query("SELECT filename FROM $database.wcf1_package_installation_file_log INNER JOIN $database.wcf1_package USING (packageID)
        WHERE application = 'wcf' AND package IN (?, ?)", PACKAGES);
    foreach ($log as ['filename' => $name]) {
        $files[$name] = is_file("$directory/$name") ? md5_file("$directory/$name") : null;
    }

    return $files;
}

/** Opens the main pages as a guest and as alice. */
function checkPages(string $core): void
{
    $board = new Board(query("SELECT boardID FROM forum1_board WHERE title = 'Update board'")[0]['boardID']);
    $thread = new Thread(query("SELECT threadID FROM forum1_thread WHERE topic = 'Update thread'")[0]['threadID']);
    $home = 'http://localhost/' . basename($core) . '/';
    $curl = curl_init();
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_COOKIEFILE => '', CURLOPT_USERAGENT => 'check-update']);
    $open = static function (string $url, ?array $form = null) use ($curl): string {
        curl_setopt_array($curl, [CURLOPT_URL => $url, CURLOPT_HTTPGET => true]);
        if ($form !== null) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($form));
        }

        return html_entity_decode((string)curl_exec($curl));
    };
    $pages = [
        'board list' => ["{$home}forum/", 'Update board'],
        'board' => [$board->getLink(), 'Update thread'],
        'thread' => [$thread->getLink(), 'Reply by bob'],
    ];
    foreach (['guest', 'alice'] as $user) {
        if ($user === 'alice') {
            $open("{$home}index.php?login/");
            preg_match('/XSRF-TOKEN\t(\S+)/', implode("\n", curl_getinfo($curl, CURLINFO_COOKIELIST)), $token);
            $open("{$home}index.php?login/", ['username' => 'alice', 'password' => 'alice', 't' => urldecode($token[1])]);
            $pages['account switcher'] = ["{$home}index.php?account-switcher/", 'bob'];
        }
        foreach ($pages as $name => [$url, $text]) {
            $page = $open($url);
            $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            expect($status === 200, "$name as $user: HTTP $status");
            expect(str_contains($page, $text), "$name as $user does not contain '$text'");
            expect(str_contains($page, 'user/' . User::getUserByUsername('alice')->userID . '-alice') || $user === 'guest', "$name: alice is not signed in");
        }
    }
    foreach (glob("$core/log/????-??-??.txt") as $log) {
        expect(false, "Logged error:\n" . substr(file_get_contents($log), 0, 2000));
    }
}

/** Every release has to accept all earlier 1.0 versions, but no other version. */
function checkPackages(string $step): void
{
    foreach (PACKAGES as $identifier) {
        $archive = new PackageArchive(__DIR__ . "/../build/packages/$step/$identifier.tar");
        $archive->openArchive();
        $version = $archive->getPackageInfo('version');
        $installed = query('SELECT packageVersion FROM wcf1_package WHERE package = ?', [$identifier])[0]['packageVersion'];
        expect($installed === $version, "$identifier is $installed, expected $version");
        foreach (['1.0.0 Beta 1', '1.0.0 Beta 10', '1.0.0 RC 1', '1.0.0', '1.0.1 dev 1', '1.0.1', '1.0.12'] as $from) {
            expect((bool)$archive->getUpdateInstructionsFor($from), "$identifier $version cannot update $from");
        }
        foreach (['0.9.0', '1.1.0', '1.10.0', '2.1.0', '11.0.0', '2.1.0 Beta 1'] as $from) {
            expect($archive->getUpdateInstructionsFor($from) === null, "$identifier $version must not update $from");
        }
    }
}

$failures = 0;
try {
    $file = $core . '/check-update.json';
    if (query('SELECT DATABASE() AS name')[0]['name'] !== basename($core)) {
        throw new RuntimeException('Expected a database matching the install directory.');
    }
    switch ($argv[2]) {
        case 'seed':
            seed();
            break;
        case 'snapshot':
            snapshot($file);
            break;
        case 'compare':
            $freshCore = realpath($argv[3]);
            $fresh = basename($freshCore);
            checkPackages($argv[4]);
            compareData($file, $fresh);
            expectEqual(schema($fresh), schema(basename($core)), 'Schema');
            expectEqual(registered($fresh), registered(basename($core)), 'Registered');
            expectEqual(installedFiles($freshCore, $fresh), installedFiles($core, basename($core)), 'File');
            checkPages($core);
            break;
        default:
            throw new RuntimeException("Unknown command: {$argv[2]}");
    }
} catch (Throwable $e) {
    fwrite(STDERR, $e . "\n");
    exit(1);
}
echo "Update {$argv[2]}: $failures failures.\n";
exit($failures ? 1 : 0);
