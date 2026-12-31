<?php

namespace forum\system\importer;

use forum\system\board\BoardPermissionHandler;
use wcf\data\object\type\ObjectTypeCache;
use wcf\system\importer\AbstractACLImporter;

/**
 * Imports board permissions.
 *
 * @license GNU Lesser General Public License <http://opensource.org/licenses/lgpl-license.php>
 */
final class BoardACLImporter extends AbstractACLImporter
{
    /**
     * @inheritDoc
     */
    protected $objectTypeName = 'com.woltlab.wbb.board';

    public function __construct()
    {
        $this->objectTypeID = ObjectTypeCache::getInstance()->getObjectTypeIDByName(
            'com.woltlab.wcf.acl',
            'com.tinsever.forum.board'
        );

        parent::__construct();
    }

    #[\Override]
    public function import($oldID, array $data, array $additionalData = [])
    {
        $result = parent::import($oldID, $data, $additionalData);
        if ($result) {
            // Imported boards must not stay public until the cache is rebuilt for another reason.
            BoardPermissionHandler::resetCache();
        }

        return $result;
    }
}
