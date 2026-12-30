<?php

use forum\data\board\BoardCache;
use forum\data\board\BoardEditor;
use forum\data\thread\ThreadAction;
use wcf\data\user\group\UserGroup;
use wcf\data\user\User;
use wcf\data\user\UserEditor;
use wcf\system\WCF;

// Run inside the fresh build container, before exporting the sample site.
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['QUERY_STRING'] = '';
$_SERVER['REQUEST_URI'] = '/playground/site/forum/';
$_SERVER['SCRIPT_NAME'] = '/playground/site/forum/index.php';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require $argv[1] . '/global.php';

$db = WCF::getDB();
$sample = User::getUserByUsername('Demo');
$author = User::getUserByUsername('Mara');
if (!$sample->userID || !$author->userID) {
    throw new RuntimeException('Sample accounts are missing.');
}
(new UserEditor($sample))->addToGroup(UserGroup::getOwnerGroupID());
$db->prepare('UPDATE wcf1_user SET registrationDate = ? WHERE userID IN (?, ?)')
    ->execute([TIME_NOW - 86400, $sample->userID, $author->userID]);
WCF::getSession()->changeUser($author, true);

// Reuse the board and category installed by the Plenum package.
$category = BoardCache::getInstance()->getBoard(1);
$defaultBoard = BoardCache::getInstance()->getBoard(2);
if (!$category->isCategory() || !$defaultBoard->isBoard() || $defaultBoard->parentID != $category->boardID) {
    throw new RuntimeException('Unexpected starter boards.');
}
(new BoardEditor($category))->update(['title' => 'Plenum ausprobieren']);
$boards = [
    ['Austausch', 'Ein Platz für Fragen, Ideen und alles rund ums Forum.', [
        ['Willkommen im Plenum', '<p>Hallo! Dieses Forum läuft in Ihrem Browser. Schreiben Sie gern eine Antwort unter dieses Thema oder legen Sie ein eigenes Thema an.</p>'],
        ['Welche Themen gehören hierher?', '<p>Hier können wir sammeln, welche Themen und Kategorien ein neues Forum braucht.</p>'],
    ]],
    ['Hilfe', 'Fragen zur Bedienung von Plenum.', [
        ['Wie abonniere ich ein Thema?', '<p>Über das Menü am Thema können Sie es abonnieren und bei neuen Antworten eine Benachrichtigung erhalten.</p>'],
    ]],
];
foreach ($boards as $index => [$title, $description, $threads]) {
    $data = [
        'title' => $title,
        'description' => $description,
        'parentID' => $category->boardID,
        'position' => $index + 1,
    ];
    if ($index === 0) {
        (new BoardEditor($defaultBoard))->update($data);
        $board = $defaultBoard;
    } else {
        $board = BoardEditor::create($data);
    }
    BoardCache::getInstance()->reload();
    foreach ($threads as [$topic, $message]) {
        (new ThreadAction([], 'create', [
            'data' => [
                'boardID' => $board->boardID,
                'topic' => $topic,
                'userID' => $author->userID,
                'username' => $author->username,
                'isDisabled' => 0,
            ],
            'postData' => ['message' => $message],
        ]))->executeAction();
    }
}

$db->prepare("UPDATE wcf1_option SET optionValue = '0' WHERE optionName IN ('enable_debug_mode', 'enable_developer_tools', 'enable_production_debug_mode')")
    ->execute();

fwrite(STDOUT, "Sample forum created.\n");
