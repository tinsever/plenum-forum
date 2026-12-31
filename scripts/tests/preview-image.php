<?php

use forum\data\post\Post;
use forum\data\thread\Thread;
use forum\page\ThreadPage;
use forum\system\post\PostPreviewImage;
use wcf\data\file\File;
use wcf\data\file\FileEditor;
use wcf\data\file\thumbnail\FileThumbnailEditor;
use wcf\system\file\processor\FileProcessor;
use wcf\system\WCF;

require_once __DIR__ . '/permissions.php';

/** @return array{int, File} attachment and file */
function attachFile(int $postID, string $mimeType, ?int $width = null, ?int $height = null): array
{
    $attachmentID = modAttach($postID);
    $extension = File::getSafeFileExtension($mimeType, '');
    $file = FileEditor::create([
        'filename' => "file.$extension",
        'fileSize' => 1,
        'fileHash' => hash('sha256', (string)$attachmentID),
        'fileExtension' => $extension,
        'objectTypeID' => FileProcessor::getInstance()->getObjectType('com.woltlab.wcf.attachment')->objectTypeID,
        'mimeType' => $mimeType,
        'width' => $width,
        'height' => $height,
        'uploadTime' => TIME_NOW,
    ]);
    sqlRowsAffected('UPDATE wcf1_attachment SET fileID = ? WHERE attachmentID = ?', [$file->fileID, $attachmentID]);

    return [$attachmentID, $file];
}

/** @return ?array{string, int, int} */
function previewImage(int $postID): ?array
{
    newRequest();
    $image = PostPreviewImage::find(new Post($postID));

    return $image === null ? null : [$image->src, $image->width, $image->height];
}

function checkPreviewImage(): void
{
    $boardID = modBoard('Images');
    $threadID = modThread($boardID, 'Images', 'alice', 100);
    $postID = (new Thread($threadID))->firstPostID;
    $setMessage = static fn(string $message) => sqlRowsAffected('UPDATE forum1_post SET message = ? WHERE postID = ?', [$message, $postID]);
    $embed = static fn(int $id) => '<woltlab-metacode data-name="attach" data-attributes="' . base64_encode("[$id,\"none\",true]") . '"></woltlab-metacode>';
    $data = static fn(File $file) => [$file->getLink(), $file->width, $file->height];

    signInGuest();
    $post = new Post($postID);
    $queries = WCF::getDB()->getQueryCount();
    expectSame(null, PostPreviewImage::find($post), 'A post without attachments has no image');
    expectSame($queries, WCF::getDB()->getQueryCount(), 'A post without attachments needs no query');

    modAttach($postID);
    attachFile($postID, 'application/pdf');
    attachFile($postID, 'image/svg+xml', 800, 600);
    expectSame(null, previewImage($postID), 'Other files are no image');
    attachFile($postID, 'image/png', 800, 199);
    expectSame(null, previewImage($postID), 'A small image is skipped');

    [$firstID, $first] = attachFile($postID, 'image/jpeg', 800, 600);
    [$secondID, $second] = attachFile($postID, 'image/webp', 1000, 500);
    expectSame($data($first), previewImage($postID), 'The first suitable image is used');
    expectSame(1, preg_match('~^https?://~', $first->getLink()), 'The URL is absolute');
    $setMessage("<p>{$embed($firstID)}</p><woltlab-spoiler data-label=\"\"><p>Secret</p></woltlab-spoiler>");
    expectSame($data($first), previewImage($postID), 'An embedded image is used');

    $setMessage("<woltlab-spoiler data-label=\"\"><p>Secret</p><p>{$embed($firstID)}</p></woltlab-spoiler><p>{$embed($secondID)}</p>");
    expectSame($data($second), previewImage($postID), 'An image within a spoiler is skipped');
    $setMessage("<woltlab-metacode data-name=\"hide\" data-attributes=\"\"><p>{$embed($firstID)}</p></woltlab-metacode>");
    expectSame($data($second), previewImage($postID), 'An image within another BBCode is skipped');
    $setMessage("<woltlab-spoiler data-label=\"\"><p>{$embed($firstID)}{$embed($secondID)}</p></woltlab-spoiler>");
    expectSame(null, previewImage($postID), 'A post with hidden images only has no image');
    $setMessage('<p>Images</p>');

    sqlRowsAffected('UPDATE forum1_post SET enableHtml = 0 WHERE postID = ?', [$postID]);
    expectSame(null, previewImage($postID), 'Imported BBCode has no image');
    sqlRowsAffected('UPDATE forum1_post SET enableHtml = 1, isDeleted = 1 WHERE postID = ?', [$postID]);
    expectSame(null, previewImage($postID), 'A deleted post has no image');
    sqlRowsAffected('UPDATE forum1_post SET isDeleted = 0 WHERE postID = ?', [$postID]);

    $permissions = static function (array $permissions) use ($boardID): void {
        signIn('dev');
        acl($boardID, 'group', 1, $permissions);
        signInGuest();
    };
    $permissions(['canDownloadAttachment' => 0]);
    expectSame(null, previewImage($postID), 'Guests cannot load the full image');

    [, $third] = attachFile($postID, 'image/png', 800, 600);
    $thumbnail = FileThumbnailEditor::create([
        'fileID' => $third->fileID,
        'identifier' => '',
        'fileHash' => hash('sha256', 'thumbnail'),
        'fileExtension' => 'webp',
        'width' => 352,
        'height' => 198,
    ]);
    expectSame([$thumbnail->getLink(), 352, 198], previewImage($postID), 'Guests can load the thumbnail');
    $permissions(['canViewAttachmentPreview' => 0]);
    expectSame(null, previewImage($postID), 'Guests cannot load the thumbnail');

    $permissions(['canDownloadAttachment' => 1, 'canViewAttachmentPreview' => 1]);
    expectSame($data($first), previewImage($postID), 'Guests can load the image again');
    $html = attempt(static fn() => renderPage(ThreadPage::class, ['id' => $threadID]));
    expectSame(true, str_contains((string)$html, '<meta property="og:image" content="' . $first->getLink() . '">'), 'The thread page uses the image');
    $permissions(['canReadThread' => 0]);
    expectSame(null, previewImage($postID), 'A post in a hidden board has no image');
}
