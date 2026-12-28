<?php

namespace App\Http\Controllers\Api;

use App\Entities\Activity;
use App\Entities\ActivityType;
use App\Entities\File;
use App\Entities\FileShare;
use App\Entities\User;
use App\Entities\UserNotification;
use App\Http\Controllers\Controller;
use App\Http\Requests\Files\MoveFileRequest;
use App\Http\Requests\Files\RecentFilesRequest;
use App\Http\Requests\Files\UploadSignatureRequest;
use App\Services\Activities\ActivityService;
use App\Services\Cloudinary\CloudinaryService;
use App\Services\Files\FileCommentService;
use App\Services\Folders\FolderNotFoundException;
use App\Services\Folders\FolderService;
use App\Services\Rag\RagService;
use Cloudinary\Api\Exception\NotFound;
use Cloudinary\Api\Exception\RateLimited;
use Doctrine\ORM\EntityManagerInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

class FileController extends Controller
{
    public function __construct(
        private readonly CloudinaryService $cloudinary,
        private readonly FolderService $folders,
        private readonly FileCommentService $comments,
        private readonly ActivityService $activities,
        private readonly RagService $rag,
        private readonly EntityManagerInterface $em,
    ) {}

    public function uploadSignature(UploadSignatureRequest $request): JsonResponse
    {
        $user = $this->user();
        $path = $request->filled('folder') ? $request->string('folder')->toString() : null;

        if ($path !== null && $this->folders->find($user, $path) === null) {
            return response()->json(['message' => 'Folder not found.'], 404);
        }

        return response()->json($this->cloudinary->createUploadSignature($user, $request->string('filename')->toString(), $path));
    }

    /**
     * Files with recent actions that concern the user, ordered by the latest one: the user opening a file (in
     * one of the viewers), sharing one of theirs, removing someone's access to it or having a file shared with
     * them, anyone commenting on a file, and anyone opening one of the user's. Only files the user can still
     * open are listed: their own and those still shared with them. The folder of files owned by others is left out.
     * See {@see RecentFilesRequest} for the filters.
     *
     * Each file carries its `last_activity`: what that latest action was and who it involved.
     * `last_accessed_at` is its time, kept for older clients. The emails of the others a file is shared with
     * are only given to its owner.
     */
    public function recent(RecentFilesRequest $request): JsonResponse
    {
        $ownFile = 'file.user = :user';
        $sharedFile = 'EXISTS (SELECT share.id FROM App\Entities\FileShare share WHERE share.file = file AND share.user = :user)';

        $query = $this->em->createQueryBuilder()
            ->select('file', 'owner', ActivityService::LATEST_KEY.' AS latestKey')
            ->from(File::class, 'file')
            ->join('file.user', 'owner')
            ->join(Activity::class, 'activity', 'WITH', 'activity.file = file AND '.$this->concernsUser())
            ->where(match ($request->ownership()) {
                'own' => $ownFile,
                'shared' => $sharedFile,
                null => "{$ownFile} OR {$sharedFile}",
            })
            ->groupBy('file', 'owner')
            ->orderBy('latestKey', $request->direction())
            ->setParameter('user', $this->user())
            ->setParameter('recentTypes', [ActivityType::FileOpened, ActivityType::FileCommented, ActivityType::FileShared, ActivityType::FileUnshared])
            ->setParameter('shared', ActivityType::FileShared)
            ->setParameter('commented', ActivityType::FileCommented)
            ->setParameter('opened', ActivityType::FileOpened)
            ->setMaxResults($request->limit());

        if ($request->formats() !== []) {
            $query->andWhere('LOWER(file.format) IN (:formats)')->setParameter('formats', $request->formats());
        }

        /** @var list<array{0: File, latestKey: string}> $rows */
        $rows = $query->getQuery()->getResult();

        $userId = $this->user()->getId();
        $activities = $this->activities->findByKeys(array_column(
            array_map(fn (array $row): array => ['fileId' => $row[0]->getId(), 'latestKey' => $row['latestKey']], $rows),
            'latestKey',
            'fileId',
        ));
        // Leaves out files deleted since the first query.
        $rows = array_values(array_filter($rows, fn (array $row): bool => isset($activities[$row[0]->getId()])));

        return response()->json([
            'files' => array_map(function (array $row) use ($userId, $activities): array {
                $file = $row[0];
                $activity = $activities[$file->getId()];
                $owner = $file->getUser();
                $actor = $activity->getUser();
                $occurredAt = $activity->getOccurredAt()->format(DATE_ATOM);

                return [
                    ...($owner->getId() === $userId ? Arr::except($file->jsonSerialize(), ['user_id']) : $file->toArrayForRecipient()),
                    'owner' => $this->person($owner),
                    'last_accessed_at' => $occurredAt,
                    'last_activity' => [
                        // Clients know these without the prefix: `opened`, `commented`, `shared` and `unshared`.
                        'type' => Str::after($activity->getType()->value, 'file_'),
                        'at' => $occurredAt,
                        'user' => $owner->getId() === $userId || in_array($actor->getId(), [$userId, $owner->getId()], true)
                            ? $this->person($actor)
                            : Arr::except($this->person($actor), ['email']),
                        'shared_with' => $activity->getTargetUser() === null ? null : $this->person($activity->getTargetUser()),
                    ],
                ];
            }, $rows),
        ]);
    }

    /**
     * DQL condition for the activities that count for the authenticated user (`:user`): what they did, files
     * shared with them, anyone's comments, and anyone opening a file of theirs. Who else opened a file shared
     * with the user, or was given access to it, is only for its owner to know. Moves are left to the folder
     * listings.
     */
    private function concernsUser(): string
    {
        return '((activity.user = :user AND activity.type IN (:recentTypes))'
            .' OR (activity.type = :shared AND activity.targetUser = :user)'
            .' OR activity.type = :commented OR (activity.type = :opened AND file.user = :user))';
    }

    /**
     * @return array{id: string, first_name: string, last_name: string, email: string}
     */
    private function person(User $user): array
    {
        return ['id' => $user->getId(), 'first_name' => $user->getFirstName(), 'last_name' => $user->getLastName(), 'email' => $user->getEmail()];
    }

    /**
     * Move one of the user's files into another folder, or to the root folder when `folder` is null.
     */
    public function move(MoveFileRequest $request, string $fileId): JsonResponse
    {
        $file = $this->findUsersFile($fileId);

        if ($file === null) {
            return response()->json(['message' => 'File not found.'], 404);
        }

        $path = $request->filled('folder') ? $request->string('folder')->toString() : null;

        try {
            return response()->json(['file' => $this->folders->moveFile($file, $path)]);
        } catch (FolderNotFoundException) {
            return response()->json(['message' => 'Folder not found.'], 404);
        } catch (NotFound) {
            return response()->json(['message' => 'File not found in Cloudinary.'], 404);
        } catch (RateLimited) {
            return response()->json(['message' => 'Cloudinary rate limit reached. Try again later.'], 429);
        }
    }

    /**
     * Delete one of the user's files: its Cloudinary asset first, then its record along with its shares,
     * comments with their annotations, and activities. An asset already gone from Cloudinary does not stop the delete.
     */
    public function destroy(string $fileId): JsonResponse|Response
    {
        $file = $this->findUsersFile($fileId);

        if ($file === null) {
            return response()->json(['message' => 'File not found.'], 404);
        }

        try {
            $this->cloudinary->destroyAsset($file->getPublicId(), $file->getResourceType(), $file->getDeliveryType());
        } catch (RateLimited) {
            return response()->json(['message' => 'Cloudinary rate limit reached. Try again later.'], 429);
        }

        $this->em->wrapInTransaction(function () use ($file): void {
            // The foreign keys cascade too, but not every connection enforces them (SQLite).
            foreach ([FileShare::class, Activity::class, UserNotification::class] as $entity) {
                $this->em->createQuery("DELETE FROM {$entity} row WHERE row.file = :file")->setParameter('file', $file)->execute();
            }
            $this->comments->deleteAllOn($file);
            $this->em->remove($file);
        });
        $this->rag->queueDeletion($fileId);

        return response()->noContent();
    }

    /**
     * The file with this ID, or null when it does not exist or belongs to another user.
     */
    private function findUsersFile(string $fileId): ?File
    {
        return $this->em->getRepository(File::class)->findOneBy(['id' => $fileId, 'user' => $this->user()]);
    }

    private function user(): User
    {
        /** @var User */
        return auth('api')->user();
    }
}
