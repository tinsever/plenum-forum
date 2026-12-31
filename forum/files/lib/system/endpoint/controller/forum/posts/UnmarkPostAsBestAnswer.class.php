<?php

namespace forum\system\endpoint\controller\forum\posts;

use forum\data\post\Post;
use forum\data\thread\ThreadAction;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use wcf\http\Helper;
use wcf\system\endpoint\PostRequest;
use wcf\system\endpoint\IController;
use wcf\system\exception\PermissionDeniedException;

/**
 * Removes the best answer mark from the post with the given id.
 *
 * @license GNU Lesser General Public License <http://opensource.org/licenses/lgpl-license.php>
 */
#[PostRequest('/forum/posts/{id:\d+}/unset-best-answer')]
final class UnmarkPostAsBestAnswer implements IController
{
    #[\Override]
    public function __invoke(ServerRequestInterface $request, array $variables): ResponseInterface
    {
        $post = Helper::fetchObjectFromRequestParameter($variables['id'], Post::class);
        if (!$post->canRead() || !($post->getThread()->canMarkBestAnswer() && $post->isBestAnswer())) {
            throw new PermissionDeniedException();
        }

        (new ThreadAction([$post->getThread()], 'setBestAnswer', ['postID' => 0]))->executeAction();

        return new JsonResponse([]);
    }
}
