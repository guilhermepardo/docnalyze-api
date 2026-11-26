<?php

declare(strict_types=1);

namespace App\Services\Files;

use App\Entities\File;
use App\Entities\FileAccess;
use App\Entities\FileShare;
use App\Entities\Folder;
use App\Entities\FolderAccess;
use App\Entities\User;
use App\Services\Folders\FolderService;
use Doctrine\ORM\EntityManagerInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Who can open a file (its owner and the users it is shared with) and the record of each time they do.
 */
class FileAccessService
{
    /** How long a signed file URL stays valid. */
    public const int SIGNED_URL_TTL_SECONDS = 600;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly FolderService $folders,
    ) {}

    /**
     * The file with this ID when the user owns it or it is shared with them; null otherwise.
     */
    public function findViewableFile(User $user, string $fileId): ?File
    {
        if (! Str::isUuid($fileId)) {
            return null;
        }

        return $this->em->getRepository(File::class)->findOneBy(['id' => $fileId, 'user' => $user])
            ?? $this->em->getRepository(FileShare::class)->findOneBy(['file' => $fileId, 'user' => $user])?->getFile();
    }

    /**
     * Record the user's access to the file, and as activity in its folder and every folder above it.
     */
    public function recordAccess(File $file, User $user, Request $request): void
    {
        $user = $this->em->getReference(User::class, $user->getId());
        $this->em->persist(new FileAccess($file, $user, $request->ip(), $request->userAgent()));

        if ($file->getFolder() !== null) {
            $this->folders->recordActivity($file->getFolder(), fn (Folder $pathFolder): FolderAccess => FolderAccess::fileAccessed($pathFolder, $user, $file));
        }

        $this->em->flush();
    }
}
