<?php

namespace App\Http\Controllers\Api;

use App\Entities\File;
use App\Entities\FileAccess;
use App\Entities\FileShare;
use App\Entities\FolderAccess;
use App\Entities\User;
use App\Http\Controllers\Controller;
use App\Http\Requests\Files\MoveFileRequest;
use App\Http\Requests\Files\RecentFilesRequest;
use App\Http\Requests\Files\UploadSignatureRequest;
use App\Services\Cloudinary\CloudinaryService;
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
     * Files the user recently opened (in one of the viewers), ordered by their last access.
     * Only files the user can still open are listed: their own and those still shared with them.
     * The folder of files owned by others is left out.
     * See {@see RecentFilesRequest} for the filters.
     */
    public function recent(RecentFilesRequest $request): JsonResponse
    {
        $ownFile = 'file.user = :user';
        $sharedFile = 'EXISTS (SELECT share.id FROM App\Entities\FileShare share WHERE share.file = file AND share.user = :user)';

        $query = $this->em->createQueryBuilder()
            ->select('file', 'owner', 'MAX(access.accessedAt) AS lastAccessedAt')
            ->from(File::class, 'file')
            ->join('file.user', 'owner')
            ->join(FileAccess::class, 'access', 'WITH', 'access.file = file AND access.user = :user')
            ->where(match ($request->ownership()) {
                'own' => $ownFile,
                'shared' => $sharedFile,
                null => "{$ownFile} OR {$sharedFile}",
            })
            ->groupBy('file', 'owner')
            ->orderBy('lastAccessedAt', $request->direction())
            ->addOrderBy('file.id', $request->direction())
            ->setParameter('user', $this->user())
            ->setMaxResults($request->limit());

        if ($request->formats() !== []) {
            $query->andWhere('LOWER(file.format) IN (:formats)')->setParameter('formats', $request->formats());
        }

        /** @var list<array{0: File, lastAccessedAt: string}> $rows */
        $rows = $query->getQuery()->getResult();

        $userId = $this->user()->getId();

        return response()->json([
            'files' => array_map(function (array $row) use ($userId): array {
                $file = $row[0];
                $owner = $file->getUser();
                $hiddenFields = $owner->getId() === $userId ? ['user_id'] : ['user_id', 'folder_id'];

                return [
                    ...Arr::except($file->jsonSerialize(), $hiddenFields),
                    'owner' => ['id' => $owner->getId(), 'first_name' => $owner->getFirstName(), 'last_name' => $owner->getLastName(), 'email' => $owner->getEmail()],
                    'last_accessed_at' => new DateTimeImmutable($row['lastAccessedAt'])->format(DATE_ATOM),
                ];
            }, $rows),
        ]);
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
     * Delete one of the user's files: its Cloudinary asset first, then its record along with its shares and
     * access history (also the folder activity about it). An asset already gone from Cloudinary does not stop the delete.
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
