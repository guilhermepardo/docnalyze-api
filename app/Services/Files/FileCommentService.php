<?php

declare(strict_types=1);

namespace App\Services\Files;

use App\Entities\ActivityType;
use App\Entities\File;
use App\Entities\FileAnnotation;
use App\Entities\FileAnnotationType;
use App\Entities\FileComment;
use App\Entities\FileShare;
use App\Entities\User;
use App\Entities\UserNotification;
use App\Services\Activities\ActivityService;
use App\Services\Notifications\NotificationService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The comments on a file, the replies to them, and the annotations some of them have. Callers check that the user
 * can open the file; this decides what they can do with each comment. Only its author changes or deletes it, except
 * that the file's owner can delete what was left by someone who can no longer open the file. Deleting a comment
 * deletes everyone's replies to it.
 */
class FileCommentService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ActivityService $activities,
        private readonly NotificationService $notifications,
    ) {}

    /**
     * The file's main comments, last written or edited first, each with its annotation, if any, how many replies
     * it has, and the annotations of those replies: they are all placed in the document, while the replies
     * themselves are only loaded when asked for.
     *
     * @return list<array<string, mixed>>
     */
    public function list(File $file, User $user): array
    {
        /** @var list<array{0: FileComment, replyCount: int|string}> $rows */
        $rows = $this->em->createQuery(
            'SELECT comment, author, COUNT(reply.id) AS replyCount, COALESCE(comment.editedAt, comment.createdAt) AS HIDDEN changedAt
            FROM '.FileComment::class.' comment JOIN comment.author author
            LEFT JOIN '.FileComment::class.' reply WITH reply.parent = comment
            WHERE comment.file = :file AND comment.parent IS NULL
            GROUP BY comment.id, author.id ORDER BY changedAt DESC, comment.id DESC'
        )->setParameter('file', $file)->getResult();

        $annotations = [];
        $replyAnnotations = [];
        foreach ($this->annotations($file) as $annotation) {
            $comment = $annotation->getComment();

            if ($comment->getParent() === null) {
                $annotations[$comment->getId()] = $annotation;
            } else {
                $replyAnnotations[$comment->getParent()->getId()][] = $annotation;
            }
        }

        $userIdsWithAccess = $this->userIdsWithAccess($file);

        return array_map(
            fn (array $row): array => $this->present(
                $row[0],
                $user,
                $userIdsWithAccess,
                $annotations[$row[0]->getId()] ?? null,
                (int) $row['replyCount'],
                $replyAnnotations[$row[0]->getId()] ?? [],
            ),
            $rows,
        );
    }

    /**
     * Replies to a main comment, last written or edited first, each with its annotation, if any.
     *
     * @return list<array<string, mixed>>
     */
    public function replies(FileComment $comment, User $user): array
    {
        /** @var list<FileComment> $replies */
        $replies = $this->em->createQuery(
            'SELECT reply, author, COALESCE(reply.editedAt, reply.createdAt) AS HIDDEN changedAt FROM '.FileComment::class.' reply JOIN reply.author author
            WHERE reply.parent = :comment ORDER BY changedAt DESC, reply.id DESC'
        )->setParameter('comment', $comment)->getResult();

        $annotations = [];
        foreach ($this->annotations($comment->getFile(), $comment) as $annotation) {
            $annotations[$annotation->getComment()->getId()] = $annotation;
        }

        $userIdsWithAccess = $this->userIdsWithAccess($comment->getFile());

        return array_map(
            fn (FileComment $reply): array => $this->present($reply, $user, $userIdsWithAccess, $annotations[$reply->getId()] ?? null),
            $replies,
        );
    }

    public function find(File $file, string $commentId): ?FileComment
    {
        return $this->em->getRepository(FileComment::class)->findOneBy(['id' => $commentId, 'file' => $file]);
    }

    private function findAnnotation(FileComment $comment): ?FileAnnotation
    {
        return $this->em->getRepository(FileAnnotation::class)->findOneBy(['comment' => $comment]);
    }

    /**
     * Save a comment or reply, with its annotation, if any, record that its author commented on the file, and notify
     * everyone else who can open it.
     *
     * @param  ?array{viewer_id: string, type: FileAnnotationType, page_index: int, bounds: list<array{x: float, y: float, width: float, height: float}>, text: string, style: array<string, string|int|float>}  $annotation
     * @param  ?FileComment  $parent  The main comment it replies to, on the same file.
     * @return array<string, mixed>
     */
    public function create(File $file, User $author, string $body, ?array $annotation = null, ?FileComment $parent = null): array
    {
        $comment = new FileComment($file, $author, $body, $parent);
        $this->em->persist($comment);
        $this->activities->record(ActivityType::FileCommented, $author, $file);
        $userIdsWithAccess = $this->userIdsWithAccess($file);
        $this->notifications->fileCommented($comment, $userIdsWithAccess);

        $saved = $annotation === null ? null : new FileAnnotation(
            $comment,
            $annotation['viewer_id'],
            $annotation['type'],
            $annotation['page_index'],
            $annotation['bounds'],
            $annotation['text'],
            $annotation['style'],
        );

        if ($saved !== null) {
            $this->em->persist($saved);
        }

        $this->em->flush();

        return $this->present($comment, $author, $userIdsWithAccess, $saved);
    }

    public function canEdit(FileComment $comment, User $user): bool
    {
        return $comment->getAuthor()->getId() === $user->getId();
    }

    /**
     * @param  ?list<string>  $userIdsWithAccess  Who can open the file, when already known.
     */
    public function canDelete(FileComment $comment, User $user, ?array $userIdsWithAccess = null): bool
    {
        if ($this->canEdit($comment, $user)) {
            return true;
        }

        $file = $comment->getFile();

        return $file->getUser()->getId() === $user->getId()
            && ! in_array($comment->getAuthor()->getId(), $userIdsWithAccess ?? $this->userIdsWithAccess($file), true);
    }

    /**
     * Change what a comment or reply says. Its annotation stays as it was made.
     *
     * @return array<string, mixed>
     */
    public function update(FileComment $comment, User $user, string $body): array
    {
        $comment->edit($body);
        $this->em->flush();

        return $this->present(
            $comment,
            $user,
            $this->userIdsWithAccess($comment->getFile()),
            $this->findAnnotation($comment),
            $this->replyCount($comment),
            $this->annotations($comment->getFile(), $comment),
        );
    }

    /**
     * Delete a comment or reply, with its annotation, and every reply to it with theirs, whoever wrote them. The
     * notifications of them go too.
     */
    public function delete(FileComment $comment): void
    {
        $replies = '(SELECT reply.id FROM '.FileComment::class.' reply WHERE reply.parent = :comment)';

        // The foreign keys cascade too, but not every connection enforces them (SQLite).
        $this->em->wrapInTransaction(function () use ($comment, $replies): void {
            foreach ([
                UserNotification::class." row WHERE row.comment = :comment OR row.comment IN {$replies}",
                FileAnnotation::class." row WHERE row.comment = :comment OR row.comment IN {$replies}",
                FileComment::class.' row WHERE row.parent = :comment',
                FileComment::class.' row WHERE row.id = :comment',
            ] as $rows) {
                $this->em->createQuery("DELETE FROM {$rows}")->setParameter('comment', $comment->getId())->execute();
            }
        });
    }

    /**
     * Delete every comment and annotation on a file that is being deleted.
     */
    public function deleteAllOn(File $file): void
    {
        // The foreign keys cascade too, but not every connection enforces them (SQLite).
        $this->em->createQuery('DELETE FROM '.FileAnnotation::class.' annotation WHERE annotation.file = :file')->setParameter('file', $file)->execute();

        foreach (['IS NOT NULL', 'IS NULL'] as $repliesThenComments) {
            $this->em->createQuery('DELETE FROM '.FileComment::class." comment WHERE comment.file = :file AND comment.parent {$repliesThenComments}")
                ->setParameter('file', $file)->execute();
        }
    }

    /**
     * The file's owner and the users it is shared with.
     *
     * @return list<string>
     */
    public function userIdsWithAccess(File $file): array
    {
        $sharedWith = $this->em->createQuery('SELECT IDENTITY(share.user) FROM '.FileShare::class.' share WHERE share.file = :file')
            ->setParameter('file', $file)->getSingleColumnResult();

        return [$file->getUser()->getId(), ...$sharedWith];
    }

    /**
     * The annotations on the file, of comments and replies alike, or only of the replies to one comment.
     *
     * @return list<FileAnnotation>
     */
    private function annotations(File $file, ?FileComment $parent = null): array
    {
        $query = $this->em->createQueryBuilder()
            ->select('annotation', 'comment')->from(FileAnnotation::class, 'annotation')->join('annotation.comment', 'comment')
            ->where('annotation.file = :file')->setParameter('file', $file);

        if ($parent !== null) {
            $query->andWhere('comment.parent = :parent')->setParameter('parent', $parent);
        }

        return $query->getQuery()->getResult();
    }

    private function replyCount(FileComment $comment): int
    {
        return $this->em->getRepository(FileComment::class)->count(['parent' => $comment]);
    }

    /**
     * @param  list<string>  $userIdsWithAccess
     * @param  list<FileAnnotation>  $replyAnnotations
     * @return array<string, mixed>
     */
    private function present(FileComment $comment, User $user, array $userIdsWithAccess, ?FileAnnotation $annotation = null, int $replyCount = 0, array $replyAnnotations = []): array
    {
        return [
            ...$comment->jsonSerialize(),
            'can_edit' => $this->canEdit($comment, $user),
            'can_delete' => $this->canDelete($comment, $user, $userIdsWithAccess),
            'annotation' => $annotation?->jsonSerialize(),
            'reply_count' => $replyCount,
            // What drawing them takes, and whose they are, without what the replies say.
            'reply_annotations' => array_map(fn (FileAnnotation $replyAnnotation): array => [
                'reply_id' => $replyAnnotation->getComment()->getId(),
                'can_edit' => $this->canEdit($replyAnnotation->getComment(), $user),
                'can_delete' => $this->canDelete($replyAnnotation->getComment(), $user, $userIdsWithAccess),
                'annotation' => $replyAnnotation->jsonSerialize(),
            ], $replyAnnotations),
        ];
    }
}
