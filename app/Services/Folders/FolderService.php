<?php

declare(strict_types=1);

namespace App\Services\Folders;

use App\Entities\File;
use App\Entities\FileAccess;
use App\Entities\FileAccessType;
use App\Entities\Folder;
use App\Entities\FolderAccess;
use App\Entities\FolderAccessType;
use App\Entities\User;
use App\Services\Cloudinary\CloudinaryService;
use App\Services\Cloudinary\FolderNotEmptyException;
use Closure;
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
     * A file's interactions are it being opened or moved into a folder. A folder's are activity
     * inside it (see {@see FolderAccess}) and the folder itself being moved into another folder.
     *
     * @param  list<Folder>  $folders
     * @param  list<File>  $files
     * @return array<string, LastInteraction>
     */
    public function lastInteractions(array $folders, array $files): array
    {
        $candidates = [];

        foreach ($this->latestFolderAccesses('folder', $folders) as $access) {
            $candidates[] = [$access->getFolder()->getId(), $this->interactionFrom($access)];
        }
        foreach ($this->latestFolderAccesses('movedFolder', $folders) as $access) {
            $candidates[] = [$access->getMovedFolder()?->getId(), $this->interactionFrom($access)];
        }
        foreach ($this->latestFolderAccesses('file', $files) as $access) {
            $candidates[] = [$access->getFile()?->getId(), $this->interactionFrom($access)];
        }
        foreach ($this->latestFileAccesses($files) as $access) {
            $candidates[] = [$access->getFile()->getId(), new LastInteraction(FolderAccessType::FileAccessed, $access->getAccessedAt(), $access->getUser(), $access->getFile())];
        }

        $latest = [];
        foreach ($candidates as [$id, $interaction]) {
            if ($id !== null && (! isset($latest[$id]) || $interaction->at > $latest[$id]->at)) {
                $latest[$id] = $interaction;
            }
        }

        return $latest;
    }

    private function interactionFrom(FolderAccess $access): LastInteraction
    {
        /** @var File|Folder $item */
        $item = $access->getFile() ?? $access->getMovedFolder();

        return new LastInteraction($access->getType(), $access->getAccessedAt(), $access->getUser(), $item);
    }

    /**
     * For each of these entities, the folder access(es) at its latest `accessed_at`, joined to `$field`.
     *
     * @param  'folder'|'movedFolder'|'file'  $field
     * @param  list<Folder>|list<File>  $entities
     * @return list<FolderAccess>
     */
    private function latestFolderAccesses(string $field, array $entities): array
    {
        if ($entities === []) {
            return [];
        }

        /** @var list<FolderAccess> */
        return $this->em->createQuery(<<<DQL
            SELECT access, user, file, movedFolder
            FROM App\Entities\FolderAccess access
            JOIN access.user user
            LEFT JOIN access.file file
            LEFT JOIN access.movedFolder movedFolder
            WHERE access.{$field} IN (:entities)
              AND access.accessedAt = (
                SELECT MAX(latest.accessedAt) FROM App\Entities\FolderAccess latest WHERE latest.{$field} = access.{$field}
              )
            DQL)
            ->setParameter('entities', $entities)
            ->getResult();
    }

    /**
     * For each of these files, the access(es) at its latest `accessed_at`.
     *
     * @param  list<File>  $files
     * @return list<FileAccess>
     */
    private function latestFileAccesses(array $files): array
    {
        if ($files === []) {
            return [];
        }

        /** @var list<FileAccess> */
        return $this->em->createQuery(<<<'DQL'
            SELECT access, user
            FROM App\Entities\FileAccess access
            JOIN access.user user
            WHERE access.file IN (:files)
              AND access.type = :opened
              AND access.accessedAt = (
                SELECT MAX(latest.accessedAt) FROM App\Entities\FileAccess latest WHERE latest.file = access.file AND latest.type = :opened
              )
            DQL)
            ->setParameter('files', $files)
            // Shares are file actions for Recent files only; this listing shows when files were opened.
            ->setParameter('opened', FileAccessType::Opened)
            ->getResult();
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
            $this->recordActivity($newParent, fn (Folder $pathFolder): FolderAccess => FolderAccess::folderMoved($pathFolder, $folder->getUser(), $folder));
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
            $this->recordActivity($folder, fn (Folder $pathFolder): FolderAccess => FolderAccess::fileMoved($pathFolder, $file->getUser(), $file));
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
     * Persist activity in `$folder` and every folder above it; flushing is left to the caller.
     *
     * @param  Closure(Folder): FolderAccess  $activityIn  Builds the activity for one folder on the path.
     */
    public function recordActivity(Folder $folder, Closure $activityIn): void
    {
        foreach ($this->withAncestors($folder) as $pathFolder) {
            $this->em->persist($activityIn($pathFolder));
        }
    }

    /**
     * The folder and every folder above it, e.g. "invoices/2026" and "invoices".
     *
     * @return list<Folder>
     */
    private function withAncestors(Folder $folder): array
    {
        $segments = explode('/', $folder->getPath());
        $paths = array_map(fn (int $depth): string => implode('/', array_slice($segments, 0, $depth)), range(1, count($segments)));

        /** @var list<Folder> */
        return $this->em->createQueryBuilder()
            ->select('folder')
            ->from(Folder::class, 'folder')
            ->where('folder.user = :user')
            ->andWhere('folder.path IN (:paths)')
            ->setParameter('user', $folder->getUser())
            ->setParameter('paths', $paths)
            ->getQuery()
            ->getResult();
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
