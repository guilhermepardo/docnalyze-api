<?php

namespace App\Http\Controllers\Api;

use App\Entities\File;
use App\Entities\FileAccess;
use App\Entities\FileShare;
use App\Entities\Folder;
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
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

class FileController extends Controller
{
    /** How long a signed file URL stays valid. */
    private const int SIGNED_URL_TTL_SECONDS = 600;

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

        return response()->json($this->cloudinary->createUploadSignature($user, $path));
    }

    /**
     * A signed, short-lived link to view a file in the browser, for its owner and for users it is shared with.
     * Each link handed out is recorded as a file access.
     */
    public function signedUrl(Request $request, string $fileId): JsonResponse
    {
        $file = $this->findUsersFile($fileId) ?? $this->findFileSharedWithUser($fileId);

        if ($file === null) {
            return response()->json(['message' => 'File not found.'], 404);
        }

        $expiresAt = new DateTimeImmutable('+'.self::SIGNED_URL_TTL_SECONDS.' seconds');
        $url = $this->cloudinary->signedFileUrl($file, $expiresAt);

        $this->recordAccess($file, $request);

        return response()->json([
            'url' => $url,
            'expires_at' => $expiresAt->format(DATE_ATOM),
        ]);
    }

    /**
     * Files the user recently opened (was handed a signed URL for), ordered by their last access.
     * Only files the user can still open are listed: their own and those still shared with them.
     * The permanent `secure_url` is left out (use the signed URL instead), and so is the folder of files owned by others.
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
                $hiddenFields = $owner->getId() === $userId ? ['secure_url', 'user_id'] : ['secure_url', 'user_id', 'folder_id'];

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
     * Record the user's access to the file, and as activity in its folder and every folder above it.
     */
    private function recordAccess(File $file, Request $request): void
    {
        $user = $this->em->getReference(User::class, $this->user()->getId());
        $this->em->persist(new FileAccess($file, $user, $request->ip(), $request->userAgent()));

        if ($file->getFolder() !== null) {
            $this->folders->recordActivity($file->getFolder(), fn (Folder $pathFolder): FolderAccess => FolderAccess::fileAccessed($pathFolder, $user, $file));
        }

        $this->em->flush();
    }

    /**
     * The file with this ID, or null when it does not exist or belongs to another user.
     */
    private function findUsersFile(string $fileId): ?File
    {
        return $this->em->getRepository(File::class)->findOneBy(['id' => $fileId, 'user' => $this->user()]);
    }

    /**
     * Another user's file with this ID, or null when it does not exist or is not shared with the user.
     */
    private function findFileSharedWithUser(string $fileId): ?File
    {
        return $this->em->getRepository(FileShare::class)->findOneBy(['file' => $fileId, 'user' => $this->user()])?->getFile();
    }

    private function user(): User
    {
        /** @var User */
        return auth('api')->user();
    }
}
