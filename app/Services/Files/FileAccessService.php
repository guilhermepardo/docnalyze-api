<?php

declare(strict_types=1);

namespace App\Services\Files;

use App\Entities\ActivityType;
use App\Entities\File;
use App\Entities\FileShare;
use App\Entities\User;
use App\Services\Activities\ActivityService;
use Doctrine\ORM\EntityManagerInterface;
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
        private readonly ActivityService $activities,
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
     * Record that the user opened the file.
     */
    public function recordAccess(File $file, User $user): void
    {
        $this->activities->record(ActivityType::FileOpened, $user, $file);
        $this->em->flush();
    }
}
