<?php

declare(strict_types=1);

namespace App\Services\Folders;

use App\Entities\Activity;
use App\Entities\ActivityType;
use App\Entities\File;
use App\Entities\Folder;
use App\Entities\User;
use App\Services\Activities\ActivityService;
use App\Services\Cloudinary\CloudinaryService;
use App\Services\Cloudinary\FolderNotEmptyException;
use Cloudinary\Api\Exception\NotFound;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * The user's folder tree. The database is the source of truth for which folders exist and what
 * they contain; every change is applied to Cloudinary first and then recorded, so a Cloudinary
 * failure leaves the database untouched.
 *
 * Paths are relative to the user's root folder (e.g. "invoices/2026"); a null folder is the root folder.
 */
class FolderService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly CloudinaryService $cloudinary,
        private readonly ActivityService $activities,
    ) {}

    public function find(User $user, string $path): ?Folder
    {
        return $this->em->getRepository(Folder::class)->findOneBy(['user' => $user, 'path' => $path]);
    }

    /**
     * @throws FolderNotFoundException
     */
    public function get(User $user, string $path): Folder
    {
        return $this->find($user, $path) ?? throw new FolderNotFoundException("Folder '{$path}' not found.");
    }

    /**
     * Direct subfolders of a folder (or of the root folder when null), ordered by name.
     *
     * @return list<Folder>
     */
    public function subfoldersOf(User $user, ?Folder $folder): array
    {
        return array_values($this->em->getRepository(Folder::class)->findBy(['user' => $user, 'parent' => $folder], ['name' => 'ASC']));
    }

    /**
     * Files directly inside a folder (or the root folder when null), ordered by file name.
     *
     * @return list<File>
     */
    public function filesIn(User $user, ?Folder $folder): array
    {
        return array_values($this->em->getRepository(File::class)->findBy(['user' => $user, 'folder' => $folder], ['originalFilename' => 'ASC']));
    }

    /**
     * The most recent interaction with each of these folders and files, keyed by their ID; items
     * nobody has interacted with yet are left out.
     *
     * A file's interactions are it being opened, commented on or moved into a folder. A folder's are
     * those with anything now inside it, at any depth, and the folder itself being moved into another folder.
     *
     * @param  list<Folder>  $folders
     * @param  list<File>  $files
     * @return array<string, LastInteraction>
     */
    public function lastInteractions(array $folders, array $files): array
    {
        return array_map(
            fn (Activity $activity): LastInteraction => new LastInteraction($activity),
            $this->activities->latest($folders, $files, LastInteraction::TYPES),
        );
    }

    /**
     * Find a folder by path, creating it and any missing parent folders in the database (not in
     * Cloudinary). Folders created here are persisted but not flushed.
     */
    public function findOrCreate(User $user, string $path): Folder
    {
        $folder = null;
        $currentPath = null;
        $isMissing = false;

        foreach (explode('/', $path) as $name) {
            $currentPath = $currentPath === null ? $name : $currentPath.'/'.$name;
            $existingFolder = $isMissing ? null : $this->find($user, $currentPath);

            if ($existingFolder === null) {
                $isMissing = true;
                $existingFolder = new Folder($user, $folder, $name);
                $this->em->persist($existingFolder);
            }

            $folder = $existingFolder;
        }

        /** @var Folder $folder */
        return $folder;
    }

    /**
     * Create a folder, together with any missing parent folders.
     *
     * @throws FolderAlreadyExistsException
     */
    public function create(User $user, string $path): Folder
    {
        if ($this->find($user, $path) !== null) {
            throw new FolderAlreadyExistsException("Folder '{$path}' already exists.");
        }

        $this->cloudinary->createFolder($user, $path);
        $folder = $this->findOrCreate($user, $path);

        try {
            $this->em->flush();
        } catch (UniqueConstraintViolationException) {
            throw new FolderAlreadyExistsException("Folder '{$path}' already exists.");
        }

        return $folder;
    }

    /**
     * Rename or move a folder together with its subfolders and files. Missing parent folders of
     * `$newPath` are created.
     *
     * @throws FolderNotFoundException
     * @throws FolderAlreadyExistsException
     */
    public function rename(User $user, string $path, string $newPath): Folder
    {
        if ($newPath === $path || str_starts_with($newPath, $path.'/')) {
            throw new InvalidArgumentException("Folder '{$path}' cannot be moved to '{$newPath}'.");
        }

        $folder = $this->get($user, $path);

        if ($this->find($user, $newPath) !== null) {
            throw new FolderAlreadyExistsException("Folder '{$newPath}' already exists.");
        }

        $this->cloudinary->renameFolder($user, $path, $newPath);

        foreach ($this->descendantsOf($folder) as $descendant) {
            $descendant->rebasePath($path, $newPath);
        }

        $oldParentId = $folder->getParent()?->getId();
        $newParent = str_contains($newPath, '/') ? $this->findOrCreate($user, Str::beforeLast($newPath, '/')) : null;
        $folder->moveTo($newParent, Str::afterLast($newPath, '/'));

        if ($newParent !== null && $newParent->getId() !== $oldParentId) {
            $this->activities->record(ActivityType::FolderMoved, $folder->getUser(), $folder);
        }

        $this->em->flush();

        return $folder;
    }

    /**
     * Move a file into another folder (null for the user's root folder).
     *
     * @throws FolderNotFoundException When the destination folder does not exist.
     */
    public function moveFile(File $file, ?string $path): File
    {
        $folder = $path === null ? null : $this->get($file->getUser(), $path);

        if ($folder?->getId() === $file->getFolder()?->getId()) {
            return $file;
        }

        $this->cloudinary->moveFile($file, $path);
        $file->placeIn($folder);

        if ($folder !== null) {
            $this->activities->record(ActivityType::FileMoved, $file->getUser(), $file);
        }

        $this->em->flush();

        return $file;
    }

    /**
     * Delete a folder that has no subfolders and no files.
     *
     * @throws FolderNotFoundException
     * @throws FolderNotEmptyException
     */
    public function delete(User $user, string $path): void
    {
        $folder = $this->get($user, $path);

        if ($this->hasContents($folder)) {
            throw new FolderNotEmptyException("Folder '{$path}' is not empty.");
        }

        try {
            // Still checks Cloudinary for files whose upload webhook has not arrived yet.
            $this->cloudinary->deleteFolder($user, $path);
        } catch (NotFound) {
            // Already gone from Cloudinary: drop the stale record below.
        }

        $this->em->remove($folder);
        $this->em->flush();
    }

    private function hasContents(Folder $folder): bool
    {
        return $this->em->getRepository(Folder::class)->findOneBy(['parent' => $folder]) !== null
            || $this->em->getRepository(File::class)->findOneBy(['folder' => $folder]) !== null;
    }

    /**
     * Every folder below `$folder`, at any depth.
     *
     * @return list<Folder>
     */
    private function descendantsOf(Folder $folder): array
    {
        $prefix = $folder->getPath().'/';

        /** @var list<Folder> */
        return $this->em->createQueryBuilder()
            ->select('folder')
            ->from(Folder::class, 'folder')
            ->where('folder.user = :user')
            ->andWhere('SUBSTRING(folder.path, 1, :prefixLength) = :prefix')
            ->setParameter('user', $folder->getUser())
            ->setParameter('prefixLength', mb_strlen($prefix))
            ->setParameter('prefix', $prefix)
            ->getQuery()
            ->getResult();
    }
}
