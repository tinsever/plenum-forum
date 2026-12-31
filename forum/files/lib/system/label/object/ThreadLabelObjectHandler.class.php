<?php

namespace forum\system\label\object;

use forum\data\board\BoardCache;
use forum\data\thread\Thread;
use wcf\system\label\LabelHandler;
use wcf\system\label\object\AbstractLabelObjectHandler;

/**
 * Label handler for threads.
 *
 * @license GNU Lesser General Public License <http://opensource.org/licenses/lgpl-license.php>
 */
final class ThreadLabelObjectHandler extends AbstractLabelObjectHandler
{
    /**
     * @inheritDoc
     */
    protected $objectType = 'com.tinsever.forum.thread';

    /**
     * Restricts the available label groups to those assigned to the given board.
     */
    public function setBoardID(int $boardID): void
    {
        $groupIDs = BoardCache::getInstance()->getLabelGroupIDs($boardID);

        $this->labelGroups = $groupIDs === [] ? [] : LabelHandler::getInstance()->getLabelGroups($groupIDs);
    }

    /**
     * Returns the label groups that are available in the given board.
     *
     * @return \wcf\data\label\group\ViewableLabelGroup[]
     */
    public static function getLabelGroupsForBoard(int $boardID, string $permission = 'canSetLabel'): array
    {
        $groupIDs = BoardCache::getInstance()->getLabelGroupIDs($boardID);
        if ($groupIDs === []) {
            return [];
        }

        return LabelHandler::getInstance()->getLabelGroups($groupIDs, true, $permission);
    }

    /**
     * Adds the labels of the thread that the active user may not set, they
     * would be removed by saving the labels of a form otherwise.
     *
     * @param int[] $labelIDs
     * @return int[]
     */
    public static function keepRestrictedLabels(Thread $thread, array $labelIDs): array
    {
        $labelGroups = self::getLabelGroupsForBoard($thread->boardID);
        foreach (self::getInstance()->getAssignedLabels([$thread->threadID], false)[$thread->threadID] ?? [] as $label) {
            if (!isset($labelGroups[$label->groupID])) {
                $labelIDs[] = $label->labelID;
            }
        }

        return \array_values(\array_unique($labelIDs));
    }

    public function getObjectTypeID(): int
    {
        return $this->objectTypeID;
    }
}
