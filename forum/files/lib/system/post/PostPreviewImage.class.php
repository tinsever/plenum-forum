<?php

namespace forum\system\post;

use forum\data\post\Post;
use wcf\data\attachment\AttachmentList;
use wcf\data\object\type\ObjectTypeCache;
use wcf\system\file\processor\ImageData;
use wcf\system\html\output\HtmlOutputProcessor;
use wcf\system\html\output\node\HtmlOutputNodeProcessor;

/**
 * Finds the image that represents a post in link previews.
 *
 * @license GNU Lesser General Public License <http://opensource.org/licenses/lgpl-license.php>
 */
final class PostPreviewImage
{
    /**
     * The same minimum that the core uses for articles.
     */
    private const MIN_SIZE = 200;

    /**
     * Returns the first image attachment that the active user may load. Without
     * the permission to download it, this is the thumbnail.
     */
    public static function find(Post $post): ?ImageData
    {
        // Spoilers cannot be recognized in imported BBCode that was not rebuilt yet.
        if (!$post->attachments || !$post->enableHtml || !$post->canRead()) {
            return null;
        }

        $attachmentList = new AttachmentList();
        $attachmentList->getConditionBuilder()->add('attachment.objectTypeID = ?', [
            ObjectTypeCache::getInstance()->getObjectTypeIDByName('com.woltlab.wcf.attachment.objectType', Post::OBJECT_TYPE),
        ]);
        $attachmentList->getConditionBuilder()->add('attachment.objectID = ?', [$post->postID]);
        $attachmentList->sqlOrderBy = 'attachment.showOrder, attachment.attachmentID';
        $attachmentList->readObjects();

        $hiddenIDs = null;
        foreach ($attachmentList as $attachment) {
            if (!$attachment->isImage || $attachment->width < self::MIN_SIZE || $attachment->height < self::MIN_SIZE) {
                continue;
            }

            $hiddenIDs ??= self::getHiddenAttachmentIDs($post);
            if (\in_array($attachment->attachmentID, $hiddenIDs, true)) {
                continue;
            }

            // This is null if the user may not download the file.
            $image = $attachment->getImageData();
            if ($image !== null) {
                return $image;
            }

            $thumbnail = $attachment->canViewPreview() ? $attachment->getFile()?->getThumbnail('') : null;
            if ($thumbnail !== null) {
                return new ImageData($thumbnail->getLink(), $thumbnail->width, $thumbnail->height);
            }
        }

        return null;
    }

    /**
     * Returns the attachments inside of spoilers and of other BBCodes, because
     * plugins can use these to hide content.
     *
     * @return int[]
     */
    private static function getHiddenAttachmentIDs(Post $post): array
    {
        $processor = new HtmlOutputNodeProcessor();
        $processor->load(new HtmlOutputProcessor(), $post->getHtmlMessage());
        $elements = $processor->getXPath()->query(
            '//woltlab-metacode[@data-name="attach"][ancestor::woltlab-spoiler or ancestor::woltlab-metacode]'
        );

        $attachmentIDs = [];
        foreach ($elements as $element) {
            \assert($element instanceof \DOMElement);
            $attachmentIDs[] = \intval($processor->parseAttributes($element->getAttribute('data-attributes'))[0] ?? 0);
        }

        return $attachmentIDs;
    }
}
