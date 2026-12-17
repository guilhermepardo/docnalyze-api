<?php

namespace App\Http\Controllers\Api;

use App\Entities\File;
use App\Entities\FileAnnotationType;
use App\Entities\FileComment;
use App\Entities\User;
use App\Events\FileCommentChanged;
use App\Http\Controllers\Controller;
use App\Http\Requests\Comments\ListCommentsRequest;
use App\Http\Requests\Comments\StoreCommentRequest;
use App\Http\Requests\Comments\UpdateCommentRequest;
use App\Services\Files\FileAccessService;
use App\Services\Files\FileCommentService;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Throwable;

/**
 * Comments on a file, with their annotations and replies, for everyone who can open the file. What the user may
 * not change is answered like what does not exist (see {@see FileCommentService} for who may).
 */
class FileCommentController extends Controller
{
    public function __construct(
        private readonly FileAccessService $fileAccess,
        private readonly FileCommentService $comments,
    ) {}

    /**
     * The main comments, or the replies to the one in `parent_id`.
     */
    public function index(ListCommentsRequest $request, string $fileId): JsonResponse
    {
        $file = $this->file($fileId);
        $parentId = $request->validated('parent_id');

        return response()->json(['comments' => $parentId === null
            ? $this->comments->list($file, $this->user())
            : $this->comments->replies($this->mainComment($file, $parentId), $this->user())]);
    }

    public function store(StoreCommentRequest $request, string $fileId): JsonResponse
    {
        $file = $this->file($fileId);
        $parentId = $request->validated('parent_id');

        $parent = $parentId === null ? null : $this->mainComment($file, $parentId);

        try {
            $comment = $this->comments->create($file, $this->user(), $request->validated('body'), $request->hasAnnotation() ? [
                'viewer_id' => $request->validated('annotation.viewer_id'),
                'type' => FileAnnotationType::from($request->validated('annotation.type')),
                'page_index' => (int) $request->validated('annotation.page_index'),
                'bounds' => $request->bounds(),
                'text' => (string) $request->validated('annotation.text'),
                'style' => $request->validated('annotation.style'),
            ] : null, $parent);
        } catch (UniqueConstraintViolationException) {
            return response()->json(['message' => 'This annotation is already saved.'], 409);
        } catch (ForeignKeyConstraintViolationException) {
            // The comment was deleted while the reply to it was being saved.
            $this->notFound('Comment');
        }

        $this->notifyOthers($file, $comment['id'], $parentId);

        return response()->json(['comment' => $comment], 201);
    }

    public function update(UpdateCommentRequest $request, string $fileId, string $commentId): JsonResponse
    {
        $file = $this->file($fileId);
        $comment = $this->comments->find($file, $commentId);

        if ($comment === null || ! $this->comments->canEdit($comment, $this->user())) {
            $this->notFound('Comment');
        }

        $annotation = $this->comments->findAnnotation($comment);
        $placement = $request->validated('annotation') ?? [];

        if ($placement !== [] && $annotation === null) {
            return response()->json(['message' => 'This comment has no annotation.'], 422);
        }

        if (isset($placement['page_index'])) {
            $placement['page_index'] = (int) $placement['page_index'];
        }
        if (isset($placement['bounds'])) {
            $placement['bounds'] = $request->bounds();
        }
        if (array_key_exists('text', $placement)) {
            $placement['text'] = (string) $placement['text'];
        }

        $updated = $this->comments->update($comment, $this->user(), $request->validated('body'), $annotation, $placement);
        $this->notifyOthers($file, $commentId, $comment->getParent()?->getId());

        return response()->json(['comment' => $updated]);
    }

    public function destroy(string $fileId, string $commentId): Response
    {
        $file = $this->file($fileId);
        $comment = $this->comments->find($file, $commentId);

        if ($comment === null || ! $this->comments->canDelete($comment, $this->user())) {
            $this->notFound('Comment');
        }

        $parentId = $comment->getParent()?->getId();
        $this->comments->delete($comment);
        $this->notifyOthers($file, $commentId, $parentId);

        return response()->noContent();
    }

    /**
     * Broadcasts a saved change to everyone who can open the file, except the browser tab that made it (it sends
     * its `X-Socket-ID`). A failed broadcast (the WebSocket server is down) is only reported: the change is
     * saved, and the others see it the next time they load the file.
     */
    private function notifyOthers(File $file, string $commentId, ?string $parentId): void
    {
        try {
            broadcast(new FileCommentChanged($this->comments->userIdsWithAccess($file), $file->getId(), $commentId, $parentId))->toOthers();
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function file(string $fileId): File
    {
        return $this->fileAccess->findViewableFile($this->user(), $fileId) ?? $this->notFound('File');
    }

    /** The comment to reply to, or whose replies to list: replies have none of their own. */
    private function mainComment(File $file, string $commentId): FileComment
    {
        $comment = $this->comments->find($file, $commentId);

        return $comment !== null && $comment->getParent() === null ? $comment : $this->notFound('Comment');
    }

    private function notFound(string $what): never
    {
        abort(response()->json(['message' => "{$what} not found."], 404));
    }

    private function user(): User
    {
        /** @var User */
        return auth('api')->user();
    }
}
