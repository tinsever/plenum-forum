<?php

namespace forum\system\thread;

use forum\data\post\Post;
use forum\data\thread\Thread;

/**
 * Describes a thread page as a schema.org `DiscussionForumPosting`.
 *
 * @license GNU Lesser General Public License <http://opensource.org/licenses/lgpl-license.php>
 * @see https://developers.google.com/search/docs/appearance/structured-data/discussion-forum
 */
final class ThreadStructuredData
{
    private const MAX_TEXT_LENGTH = 5000;

    /**
     * @param iterable<Post> $posts posts of the current page
     * @param string $url link to the first page, even on later pages
     */
    public function __construct(
        private readonly Thread $thread,
        private readonly iterable $posts,
        private readonly string $url
    ) {}

    /**
     * Returns null if there is no public first post to describe.
     *
     * @return array<string, mixed>|null
     */
    public function getData(): ?array
    {
        if ($this->thread->isDeleted || $this->thread->isDisabled) {
            return null;
        }

        $firstPost = null;
        $replies = [];
        foreach ($this->posts as $post) {
            if ($post->postID == $this->thread->firstPostID) {
                $firstPost = $post;
            } else {
                $replies[] = $post;
            }
        }

        // The first post is on another page.
        $firstPost ??= $this->thread->getFirstPost();
        $content = $firstPost === null ? null : $this->getContent($firstPost);
        if ($content === null) {
            return null;
        }

        $data = [
            '@context' => 'https://schema.org',
            '@type' => 'DiscussionForumPosting',
            'headline' => $this->thread->topic,
            'url' => $this->url,
            ...$content,
            'commentCount' => $this->thread->replies,
        ];
        foreach ($replies as $post) {
            $content = $this->getContent($post);
            if ($content !== null) {
                $data['comment'][] = ['@type' => 'Comment', 'url' => $post->getLink(), ...$content];
            }
        }

        return $data;
    }

    /**
     * Returns JSON that is safe inside of a script element.
     */
    public function toJson(): ?string
    {
        $data = $this->getData();
        if ($data === null) {
            return null;
        }

        return \json_encode(
            $data,
            \JSON_HEX_TAG | \JSON_HEX_AMP | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE
                | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_THROW_ON_ERROR
        );
    }

    /**
     * Returns null for posts without text and for hidden posts, even if the
     * active user is a moderator.
     *
     * @return array<string, mixed>|null
     */
    private function getContent(Post $post): ?array
    {
        if ($post->isDeleted || $post->isDisabled || !$post->canRead()) {
            return null;
        }

        $text = $post->getMetaDescription(self::MAX_TEXT_LENGTH);
        if ($text === '') {
            return null;
        }

        $author = ['@type' => 'Person', 'name' => $post->username];
        if ($post->userID) {
            $author['url'] = $post->getUserProfile()->getLink();
        }

        return [
            'author' => $author,
            'datePublished' => \gmdate(\DATE_ATOM, $post->time),
            'text' => $text,
        ];
    }
}
