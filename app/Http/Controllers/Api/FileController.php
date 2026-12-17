<?php

namespace App\Http\Controllers\Api;

use App\Entities\File;
use App\Entities\FileAccess;
use App\Entities\FileAccessType;
use App\Entities\FileShare;
use App\Entities\FolderAccess;
use App\Entities\User;
use App\Http\Controllers\Controller;
use App\Http\Requests\Files\MoveFileRequest;
use App\Http\Requests\Files\RecentFilesRequest;
use App\Http\Requests\Files\UploadSignatureRequest;
use App\Services\Cloudinary\CloudinaryService;
use App\Services\Files\FileCommentService;
use App\Services\Folders\FolderNotFoundException;
use App\Services\Folders\FolderService;
use Cloudinary\Api\Exception\NotFound;
use Cloudinary\Api\Exception\RateLimited;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;

class FileController extends Controller
{
    public function __construct(
        private readonly CloudinaryService $cloudinary,
        private readonly FolderService $folders,
        private readonly FileCommentService $comments,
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
     * Files the user recently acted on, ordered by their latest action: opening a file (in one of the
     * viewers), sharing one of their files or removing someone's access to it, or having a file
     * shared with them. Only files the user
     * can still open are listed: their own and those still shared with them. The folder of files
     * owned by others is left out. See {@see RecentFilesRequest} for the filters.
     *
     * Each file carries its `last_activity`: what that latest action was and who it involved.
     * `last_accessed_at` is its time, kept for older clients.
     */
    public function recent(RecentFilesRequest $request): JsonResponse
    {
        $ownFile = 'file.user = :user';
        $sharedFile = 'EXISTS (SELECT share.id FROM App\Entities\FileShare share WHERE share.file = file AND share.user = :user)';

        $query = $this->em->createQueryBuilder()
            ->select('file', 'owner', 'MAX(access.accessedAt) AS lastAccessedAt')
            ->from(File::class, 'file')
            ->join('file.user', 'owner')
            ->join(FileAccess::class, 'access', 'WITH', 'access.file = file AND '.$this->usersActions('access'))
            ->where(match ($request->ownership()) {
                'own' => $ownFile,
                'shared' => $sharedFile,
                null => "{$ownFile} OR {$sharedFile}",
            })
            ->groupBy('file', 'owner')
            ->orderBy('lastAccessedAt', $request->direction())
            ->addOrderBy('file.id', $request->direction())
            ->setParameter('user', $this->user())
            ->setParameter('shared', FileAccessType::Shared)
            ->setMaxResults($request->limit());

        if ($request->formats() !== []) {
            $query->andWhere('LOWER(file.format) IN (:formats)')->setParameter('formats', $request->formats());
        }

        /** @var list<array{0: File, lastAccessedAt: string}> $rows */
        $rows = $query->getQuery()->getResult();

        $userId = $this->user()->getId();
        $latestActions = $this->latestActions(array_map(fn (array $row): File => $row[0], $rows));

        return response()->json([
            'files' => array_map(function (array $row) use ($userId, $latestActions): array {
                $file = $row[0];
                $owner = $file->getUser();
                $hiddenFields = $owner->getId() === $userId ? ['user_id'] : ['user_id', 'folder_id'];
                $action = $latestActions[$file->getId()] ?? null;

                return [
                    ...Arr::except($file->jsonSerialize(), $hiddenFields),
                    'owner' => $this->person($owner),
                    'last_accessed_at' => new DateTimeImmutable($row['lastAccessedAt'])->format(DATE_ATOM),
                    'last_activity' => $action === null ? null : [
                        'type' => $action->getType()->value,
                        'at' => $action->getAccessedAt()->format(DATE_ATOM),
                        'user' => $this->person($action->getUser()),
                        'shared_with' => $action->getSharedWith() === null ? null : $this->person($action->getSharedWith()),
                    ],
                ];
            }, $rows),
        ]);
    }

    /**
     * DQL condition for the file actions that count for the authenticated user (`:user`): those they
     * took (opening a file, sharing one of theirs or removing a share) and shares made with them (`:shared` is
     * {@see FileAccessType::Shared}).
     */
    private function usersActions(string $alias): string
    {
        return "({$alias}.user = :user OR ({$alias}.type = :shared AND {$alias}.sharedWith = :user))";
    }

    /**
     * The authenticated user's latest action on each of these files, keyed by file ID.
     *
     * @param  list<File>  $files
     * @return array<string, FileAccess>
     */
    private function latestActions(array $files): array
    {
        if ($files === []) {
            return [];
        }

        /** @var list<FileAccess> $actions */
        $actions = $this->em->createQueryBuilder()
            ->select('access', 'actor', 'sharedWith')
            ->from(FileAccess::class, 'access')
            ->join('access.user', 'actor')
            ->leftJoin('access.sharedWith', 'sharedWith')
            ->where('access.file IN (:files)')
            ->andWhere($this->usersActions('access'))
            ->andWhere('access.accessedAt = (SELECT MAX(latest.accessedAt) FROM '.FileAccess::class.' latest WHERE latest.file = access.file AND '.$this->usersActions('latest').')')
            ->setParameter('files', $files)
            ->setParameter('user', $this->user())
            ->setParameter('shared', FileAccessType::Shared)
            ->getQuery()
            ->getResult();

        $latest = [];
        foreach ($actions as $action) {
            $fileId = $action->getFile()->getId();
            // Two actions in the same second: the later UUIDv7 is the later one.
            if (! isset($latest[$fileId]) || strcmp($action->getId(), $latest[$fileId]->getId()) > 0) {
                $latest[$fileId] = $action;
            }
        }

        return $latest;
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
     * comments with their annotations, and access history (also the folder activity about it). An asset already gone from Cloudinary does not stop the delete.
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
            foreach ([FileShare::class, FileAccess::class, FolderAccess::class] as $entity) {
                $this->em->createQuery("DELETE FROM {$entity} row WHERE row.file = :file")->setParameter('file', $file)->execute();
            }
            $this->comments->deleteAllOn($file);
            $this->em->remove($file);
        });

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
