<?php

namespace forum\data\thread;

use forum\data\post\Post;
use forum\system\board\BoardListBuilder;
use forum\system\cache\runtime\ThreadRuntimeCache;
use wcf\data\DatabaseObjectEditor;
use wcf\system\database\util\PreparedStatementConditionBuilder;
use wcf\system\moderation\queue\ModerationQueueManager;
use wcf\system\WCF;

/**
 * Provides functions to edit threads.
 *
 * @license GNU Lesser General Public License <http://opensource.org/licenses/lgpl-license.php>
 *
 * @mixin Thread
 * @extends DatabaseObjectEditor<Thread>
 */
class ThreadEditor extends DatabaseObjectEditor
{
    /**
     * @inheritDoc
     */
    protected static $baseClass = Thread::class;

    /**
     * Serialize reply insertion and rebuilds on the same thread. Lock before
     * the INSERT, which would otherwise take a shared foreign key lock first.
     *
     * @template T
     * @param \Closure(?Thread): T $operation
     * @return T
     */
    public function withPostLock(\Closure $operation, bool $lockBoardForUpdate = false): mixed
    {
        $db = WCF::getDB();
        $db->beginTransaction();
        try {
            // Updating lastPostTime checks the board foreign key. Lock the
            // board first, exclusively only when replacing its preview rows.
            $boardLock = $lockBoardForUpdate ? 'FOR UPDATE' : 'LOCK IN SHARE MODE';
            $db->prepare('SELECT boardID FROM forum1_board WHERE boardID = ? ' . $boardLock)
                ->execute([$this->boardID]);
            $statement = $db->prepare('SELECT * FROM forum1_thread WHERE threadID = ? FOR UPDATE');
            $statement->execute([$this->threadID]);
            $result = $operation($statement->fetchSingleObject(Thread::class));
        } catch (\Throwable $e) {
            $db->rollBackTransaction();
            throw $e;
        }

        // Commit outside the catch. WSC decrements the depth before releasing
        // a savepoint, so rolling back a failed release would undo the caller.
        $db->commitTransaction();
        ThreadRuntimeCache::getInstance()->removeObject($this->threadID);
        self::resetUnreadCounters();

        return $result;
    }

    /**
     * Call inside the same withPostLock() operation that inserts the visible reply.
     */
    public function addPost(Post $post): void
    {
        // Count every reply, but only join a newer post using the same order as rebuild().
        $sql = "UPDATE      forum1_thread thread
                LEFT JOIN   forum1_post post
                ON          post.postID = ?
                        AND (post.time, post.postID) > (thread.lastPostTime, COALESCE(thread.lastPostID, 0))
                SET         thread.replies = thread.replies + 1,
                            thread.attachments = thread.attachments + ?,
                            thread.lastPostID = COALESCE(post.postID, thread.lastPostID),
                            thread.lastPostTime = COALESCE(post.time, thread.lastPostTime),
                            thread.lastPosterID = IF(post.postID IS NULL, thread.lastPosterID, post.userID),
                            thread.lastPoster = COALESCE(post.username, thread.lastPoster)
                WHERE       thread.threadID = ?";
        $statement = WCF::getDB()->prepare($sql);
        $statement->execute([$post->postID, $post->attachments, $this->threadID]);
    }

    /**
     * Recalculates the counters and the first and last post of this thread.
     *
     * @return bool false if the thread does not contain any posts
     */
    public function rebuild(): bool
    {
        // A new transaction takes its first snapshot after the thread lock.
        // An outer REPEATABLE READ transaction may already have an old snapshot.
        // Core versions before 6.2.8 cannot report the depth. Use a current
        // read there too, so a rebuild cannot miss a committed reply.
        $db = WCF::getDB();
        $lock = \method_exists($db, 'isInsideTransaction') && !$db->isInsideTransaction() ? '' : ' FOR UPDATE';

        return $this->withPostLock(fn (?Thread $thread) => $thread && $this->rebuildLocked($thread, $lock));
    }

    private function rebuildLocked(Thread $thread, string $lock): bool
    {
        // first post, regardless of its state
        $sql = "SELECT      postID, time, userID, username
                FROM        forum1_post
                WHERE       threadID = ?
                ORDER BY    time ASC, postID ASC" . $lock;
        $statement = WCF::getDB()->prepare($sql, 1);
        $statement->execute([$this->threadID]);
        $firstPost = $statement->fetchArray();
        if (!$firstPost) {
            return false;
        }

        $sql = "SELECT  COUNT(*) AS posts, COALESCE(SUM(attachments), 0) AS attachments,
                        SUM(CASE WHEN pollID IS NULL THEN 0 ELSE 1 END) AS polls,
                        COALESCE(SUM(cumulativeLikes), 0) AS cumulativeLikes
                FROM    forum1_post
                WHERE   threadID = ?
                    AND isDeleted = ?
                    AND isDisabled = ?" . $lock;
        $statement = WCF::getDB()->prepare($sql);
        $statement->execute([$this->threadID, 0, 0]);
        $counts = $statement->fetchArray();

        $sql = "SELECT      postID, time, userID, username
                FROM        forum1_post
                WHERE       threadID = ?
                        AND isDeleted = ?
                        AND isDisabled = ?
                ORDER BY    time DESC, postID DESC" . $lock;
        $statement = WCF::getDB()->prepare($sql, 1);
        $statement->execute([$this->threadID, 0, 0]);
        $lastPost = $statement->fetchArray() ?: $firstPost;

        // the first post of a thread is not counted as a reply, even if it is hidden
        $replies = \max(0, $counts['posts'] - 1);

        $data = [
            'firstPostID' => $firstPost['postID'],
            'time' => $firstPost['time'],
            'userID' => $firstPost['userID'],
            'username' => $firstPost['username'],
            'lastPostID' => $lastPost['postID'],
            'lastPostTime' => $lastPost['time'],
            'lastPosterID' => $lastPost['userID'],
            'lastPoster' => $lastPost['username'],
            'replies' => $replies,
            'attachments' => $counts['attachments'],
            'polls' => $counts['polls'] ?? 0,
            'cumulativeLikes' => $counts['cumulativeLikes'],
        ];

        // the best answer must be part of the thread
        if ($thread->bestAnswerPostID) {
            $sql = "SELECT  COUNT(*)
                    FROM    forum1_post
                    WHERE   postID = ?
                        AND threadID = ?" . $lock;
            $statement = WCF::getDB()->prepare($sql);
            $statement->execute([$thread->bestAnswerPostID, $this->threadID]);
            if (!$statement->fetchSingleColumn()) {
                $data['bestAnswerPostID'] = null;
            }
        }

        $this->update($data);

        // keep moved thread links in sync
        $sql = "UPDATE  forum1_thread
                SET     topic = ?,
                        lastPostTime = ?,
                        replies = ?
                WHERE   movedThreadID = ?";
        $statement = WCF::getDB()->prepare($sql);
        $statement->execute([$thread->topic, $data['lastPostTime'], $replies, $this->threadID]);

        return true;
    }

    public function updatePollCounter(): void
    {
        $sql = "UPDATE  forum1_thread
                SET     polls = (
                            SELECT  COUNT(pollID)
                            FROM    forum1_post
                            WHERE   threadID = ?
                                AND isDeleted = 0
                                AND isDisabled = 0
                        )
                WHERE   threadID = ?";
        $statement = WCF::getDB()->prepare($sql);
        $statement->execute([$this->threadID, $this->threadID]);
    }

    /**
     * Assigns the queues of the threads and their posts to the moderators of the current board.
     *
     * @param int[] $threadIDs
     */
    public static function updateModerationQueues(array $threadIDs): void
    {
        $manager = ModerationQueueManager::getInstance();
        foreach ([
            'com.tinsever.forum.thread' => 'thread.threadID = queue.objectID',
            Post::OBJECT_TYPE => 'thread.threadID = (SELECT threadID FROM forum1_post WHERE postID = queue.objectID)',
        ] as $objectType => $join) {
            $conditions = new PreparedStatementConditionBuilder();
            $conditions->add('queue.objectTypeID IN (?)', [self::getModerationObjectTypeIDs($objectType)]);
            $conditions->add('thread.threadID IN (?)', [$threadIDs]);
            $conditions->add('queue.containerID <> thread.boardID');
            $sql = "SELECT      queue.queueID, thread.boardID
                    FROM        wcf1_moderation_queue queue
                    INNER JOIN  forum1_thread thread
                    ON          {$join}
                    {$conditions}";
            $statement = WCF::getDB()->prepare($sql);
            $statement->execute($conditions->getParameters());

            // WSC stores once and for all whether a user is responsible for a queue
            $updateStatement = WCF::getDB()->prepare("UPDATE wcf1_moderation_queue SET containerID = ? WHERE queueID = ?");
            $deleteStatement = WCF::getDB()->prepare("DELETE FROM wcf1_moderation_queue_to_user WHERE queueID = ?");
            foreach ($statement->fetchMap('queueID', 'boardID') as $queueID => $boardID) {
                $updateStatement->execute([$boardID, $queueID]);
                $deleteStatement->execute([$queueID]);
            }
        }
        $manager->resetModerationCount();
    }

    /**
     * Discards which users are responsible for the queues, WSC determines them again on demand.
     */
    public static function resetModerationQueueAssignments(): void
    {
        $conditions = new PreparedStatementConditionBuilder();
        $conditions->add('objectTypeID IN (?)', [\array_merge(
            self::getModerationObjectTypeIDs('com.tinsever.forum.thread'),
            self::getModerationObjectTypeIDs(Post::OBJECT_TYPE)
        )]);
        $sql = "DELETE FROM wcf1_moderation_queue_to_user
                WHERE       queueID IN (SELECT queueID FROM wcf1_moderation_queue {$conditions})";
        $statement = WCF::getDB()->prepare($sql);
        $statement->execute($conditions->getParameters());
        ModerationQueueManager::getInstance()->resetModerationCount();
    }

    /**
     * @return int[]
     */
    private static function getModerationObjectTypeIDs(string $objectType): array
    {
        $manager = ModerationQueueManager::getInstance();

        return \array_map(
            static fn(string $definitionName) => $manager->getObjectTypeID($definitionName, $objectType),
            $manager->getDefinitionNamesByObjectType($objectType)
        );
    }

    /**
     * Resets the cached unread thread counters for this request.
     */
    public static function resetUnreadCounters(): void
    {
        BoardListBuilder::resetUnreadThreadCounts();
    }
}
