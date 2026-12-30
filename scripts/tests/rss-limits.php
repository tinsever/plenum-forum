<?php

use forum\data\board\BoardCache;
use forum\data\board\BoardEditor;
use forum\data\rss\feed\RssFeed;
use forum\data\rss\feed\RssFeedEditor;
use forum\system\rss\RssFeedImporter;
use forum\system\rss\RssFeedReader;
use wcf\system\WCF;

function rssFixture(int $count, string $head = '', string $extra = ''): string
{
    $items = '';
    for ($i = 1; $i <= $count; $i++) {
        $items .= "<item><title>Entry $i</title><guid>entry-$i</guid></item>";
    }

    return "<?xml version=\"1.0\"?>{$head}<rss version=\"2.0\"><channel>{$items}{$extra}</channel></rss>";
}

function checkRssLimits(): void
{
    $reader = new RssFeedReader();
    expectSame(20, count($reader->parse(rssFixture(20))), 'Small feeds are read completely');
    expectSame(1000, count($reader->parse(rssFixture(5000))), 'The number of entries is limited');
    $categories = str_repeat('<category>x</category>', 500);
    $item = $reader->parse(rssFixture(0, '', "<item><title>Tags</title>$categories</item>"))[0];
    expectSame(25, count($item->categories), 'The number of categories is limited');
    foreach ([
        'too many elements' => rssFixture(0, '', str_repeat('<a/>', 300000)),
        'entities' => rssFixture(0, '<!DOCTYPE rss [<!ENTITY a "aaaa">]>', '<item><title>&a;&a;</title></item>'),
    ] as $case => $xml) {
        try {
            $reader->parse($xml);
            $rejected = false;
        } catch (Exception) {
            $rejected = true;
        }
        expectSame(true, $rejected, "A feed with $case is rejected");
    }

    // The importer loads the feed from the web server of this installation.
    $board = BoardEditor::create(['title' => 'Feeds']);
    BoardCache::getInstance()->reload();
    $file = $GLOBALS['core'] . '/rss-fixture.xml';
    file_put_contents($file, rssFixture(149, '', '<item><title>Copy</title><guid>entry-1</guid></item>'));
    try {
        $feed = RssFeedEditor::create([
            'boardID' => $board->boardID,
            'url' => 'http://localhost/' . basename($GLOBALS['core']) . '/rss-fixture.xml',
            'searchKeywords' => '',
            'threadTags' => '',
        ]);
        $importer = new RssFeedImporter();
        $counts = [$importer->import($feed), $importer->import($feed), $importer->import($feed)];
        expectSame(null, (new RssFeed($feed->feedID))->lastError, 'The feed is imported without errors');
        expectSame([100, 49, 0], $counts, 'Later runs import the remaining entries once');

        // An unknown language violates a foreign key while the thread is created.
        WCF::getDB()->prepare('DELETE FROM forum1_rss_feed_log')->execute();
        (new RssFeedEditor($feed))->update(['lastRun' => 0]);
        $broken = new RssFeed(null, ['languageID' => 999999] + $feed->getData());
        try {
            $importer->import($broken);
            $continued = true;
        } catch (Throwable) {
            $continued = false;
        }
        expectSame(true, $continued, 'A failing feed does not stop the next feeds');
        $feed = new RssFeed($feed->feedID);
        expectSame(TIME_NOW, $feed->lastRun, 'A failing feed waits for its next cycle');
        expectSame(true, $feed->lastError !== null, 'The error of a failing feed is stored');
    } finally {
        unlink($file);
    }
}
