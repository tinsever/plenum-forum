<?php

use forum\data\board\BoardCache;
use forum\data\board\BoardEditor;
use forum\data\post\Post;
use forum\data\post\PostAction;
use forum\data\post\PostEditor;
use forum\data\thread\ThreadAction;
use forum\data\thread\ThreadEditor;
use wcf\system\acl\ACLHandler;
use wcf\system\exception\PermissionDeniedException;
use wcf\system\WCF;

/**
 * The generic AJAX proxy can address every public method. Only actions that
 * check their own permissions may pass the validation.
 */
function checkActionAuthorization(): void
{
    $board = BoardEditor::create(['title' => 'Actions']);
    BoardCache::getInstance()->reload();
    $thread = fixtureThread($board->boardID, TIME_NOW);
    $post = PostEditor::create(['threadID' => $thread->threadID, 'time' => TIME_NOW, 'message' => '<p>Post</p>']);

    $validated = [
        PostAction::class => ['quickReply', 'beginEdit', 'save'],
        ThreadAction::class => ['markAsRead'],
    ];
    foreach ([PostAction::class => $post->postID, ThreadAction::class => $thread->threadID] as $class => $objectID) {
        foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->isConstructor() || in_array($method->name, $validated[$class], true)) {
                continue;
            }
            try {
                (new $class([$objectID], $method->name, ['data' => []]))->validateAction();
                $denied = false;
            } catch (PermissionDeniedException) {
                $denied = true;
            }
            expectSame(true, $denied, "{$class}::{$method->name}() is not available to the AJAX proxy");
        }
    }
}

/** Requests must not be able to set the parameters create() trusts. */
function checkQuickReplyParameters(): void
{
    $board = BoardEditor::create(['title' => 'Moderated']);
    $statement = WCF::getDB()->prepare('INSERT INTO wcf1_acl_option_to_user (optionID, objectID, userID, optionValue)
        SELECT optionID, ?, ?, 0 FROM wcf1_acl_option WHERE objectTypeID = ? AND optionName = ?');
    foreach (['canReplyThreadWithoutModeration', 'canEnablePost', 'canStartPoll'] as $permission) {
        $statement->execute([
            $board->boardID,
            WCF::getUser()->userID,
            ACLHandler::getInstance()->getObjectTypeID('com.tinsever.forum.board'),
            $permission,
        ]);
    }
    BoardCache::getInstance()->reload();
    BoardEditor::resetCache();

    $thread = fixtureThread($board->boardID, TIME_NOW - 10);
    PostEditor::create(['threadID' => $thread->threadID, 'time' => $thread->time, 'message' => '<p>Post</p>']);
    (new ThreadEditor($thread))->rebuild();

    $poll = ['question' => 'Injected', 'options' => [['optionID' => 0, 'optionValue' => 'A']]];
    $cases = [
        'regular reply' => [],
        'isFirstPost' => ['isFirstPost' => 1],
        'pollData' => ['pollData' => $poll],
        'pollData column' => ['pollData' => $poll + ['maxVotes) SELECT 1 -- ' => 1]],
        'attachmentHandler' => ['attachmentHandler' => ['x']],
    ];
    foreach ($cases as $case => $parameters) {
        WCF::getDB()->prepare('DELETE FROM wcf1_flood_control')->execute();
        try {
            $action = new PostAction([], 'quickReply', $parameters + [
                'objectID' => $thread->threadID,
                'lastPostTime' => TIME_NOW,
                'pageNo' => 99,
                'data' => ['message' => '<p>Reply</p>'],
            ]);
            $action->validateAction();
            $action->executeAction();
        } catch (Throwable $e) {
            expectSame(null, $e::class . ': ' . $e->getMessage(), "Quick reply with $case");
            continue;
        }

        $statement = WCF::getDB()->prepare('SELECT MAX(postID) FROM forum1_post WHERE threadID = ?');
        $statement->execute([$thread->threadID]);
        $post = new Post($statement->fetchSingleColumn());
        expectSame(1, $post->isDisabled, "Quick reply with $case still needs approval");
        expectSame(null, $post->pollID, "Quick reply with $case has no poll");
    }
}
