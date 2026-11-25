<?php

declare(strict_types=1);

namespace App\Services\Cloudinary;

use App\Entities\File;
use App\Entities\User;
use App\Services\Folders\FolderService;
use Cloudinary\Api\ApiUtils;
use Cloudinary\Api\Exception\NotFound;
use Cloudinary\Cloudinary;
use Cloudinary\Utils;
use DateTimeImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Single entry point for everything the API does with Cloudinary.
 */
class CloudinaryService
{
    /**
     * A folder path relative to the user's root folder: one or more `/`-separated names made of
     * letters, digits, `_`, `-`, `.` and single inner spaces. `.` and `..` are never valid names.
     */
    public const string FOLDER_PATH_PATTERN = '#^(?!(?:.*/)?\.{1,2}(?:/|$))[\p{L}\p{N}_.\-]+(?: [\p{L}\p{N}_.\-]+)*(?:/[\p{L}\p{N}_.\-]+(?: [\p{L}\p{N}_.\-]+)*)*$#u';

    public function __construct(
        private readonly Cloudinary $cloudinary,
        private readonly string $baseFolder,
    ) {}

    /**
     * Signed parameters that let the frontend upload one file directly to Cloudinary,
     * restricted to the user's own folder. Cloudinary rejects the signature after one hour.
     *
     * Cloudinary signs every parameter sent with the upload, and the Upload Widget always sends
     * `source=uw`, so it has to be part of the signed set (clients must send it back unchanged).
     *
     * `use_filename=true` + `unique_filename=false` make the public ID the original file name
     * (no random suffix). Uploading a file with the same name again replaces the existing one.
     *
     * @param  ?string  $path  Folder to upload into, relative to the user's root folder; null for the root folder.
     * @return array{upload_url: string, cloud_name: string, api_key: string, timestamp: int, folder: string, source: string, use_filename: bool, unique_filename: bool, signature: string}
     */
    public function createUploadSignature(User $user, ?string $path = null): array
    {
        $cloud = $this->cloudinary->configuration->cloud;

        $signedParameters = [
            'folder' => $path === null ? $this->folderFor($user) : $this->userFolderPath($user, $path),
            'source' => 'uw',
            'timestamp' => time(),
            'unique_filename' => 'false',
            'use_filename' => 'true',
        ];

        $signature = ApiUtils::signParameters(
            $signedParameters,
            (string) $cloud->apiSecret,
            $cloud->signatureAlgorithm,
            $cloud->signatureVersion,
        );

        return [
            'upload_url' => "https://api.cloudinary.com/v1_1/{$cloud->cloudName}/auto/upload",
            'cloud_name' => (string) $cloud->cloudName,
            'api_key' => (string) $cloud->apiKey,
            'timestamp' => $signedParameters['timestamp'],
            'folder' => $signedParameters['folder'],
            'source' => $signedParameters['source'],
            'use_filename' => true,
            'unique_filename' => false,
            'signature' => $signature,
        ];
    }

    public function folderFor(User $user): string
    {
        return $this->usersFolder().'/'.$user->getId();
    }

    /**
     * Folder operations take paths relative to the user's root folder ({@see folderFor()}) and never
     * accept a full Cloudinary path, so a user can only ever act inside their own folder tree.
     *
     * Cloudinary creates missing parent folders too, and answers 200 for a folder that already exists:
     * callers check for existing folders themselves (see {@see FolderService}).
     */
    public function createFolder(User $user, string $path): void
    {
        $this->cloudinary->adminApi()->createFolder($this->userFolderPath($user, $path));
    }

    /**
     * Rename or move a folder, together with its subfolders and files, inside the user's folder tree.
     * Requires dynamic folder mode on the Cloudinary account.
     *
     * @throws NotFound When the folder does not exist.
     */
    public function renameFolder(User $user, string $path, string $newPath): void
    {
        $this->cloudinary->adminApi()->renameFolder(
            $this->userFolderPath($user, $path),
            $this->userFolderPath($user, $newPath),
        );
    }

    /**
     * A signed link that opens the file in the browser until `$expiresAt`. It is signed locally with
     * the API secret (no Cloudinary request), and Cloudinary rejects it once it has expired.
     */
    public function signedFileUrl(File $file, DateTimeImmutable $expiresAt): string
    {
        return $this->cloudinary->uploadApi()->privateDownloadUrl(
            $file->getPublicId(),
            // `raw` uploads have no format: their public ID already ends with the file extension.
            (string) $file->getFormat(),
            [
                'resource_type' => $file->getResourceType(),
                'type' => 'upload',
                'expires_at' => $expiresAt->getTimestamp(),
            ],
        );
    }

    /**
     * Move an uploaded file into another folder of the user's folder tree (null for the root folder).
     * Requires dynamic folder mode: only the asset folder changes, so the public ID and URLs stay the same.
     *
     * @throws NotFound When the asset no longer exists in Cloudinary.
     */
    public function moveFile(File $file, ?string $path): void
    {
        $user = $file->getUser();

        $this->cloudinary->adminApi()->update($file->getPublicId(), [
            'resource_type' => $file->getResourceType(),
            'type' => 'upload',
            'asset_folder' => $path === null ? $this->folderFor($user) : $this->userFolderPath($user, $path),
        ]);
    }

    /**
     * Delete a folder that has no subfolders and no files.
     *
     * @throws NotFound When the folder does not exist.
     * @throws FolderNotEmptyException When the folder still has subfolders or files.
     */
    public function deleteFolder(User $user, string $path): void
    {
        $fullPath = $this->userFolderPath($user, $path);
        $adminApi = $this->cloudinary->adminApi();

        // Cloudinary would delete a folder whose subfolders are empty along with them; reject that too.
        $subfolders = $adminApi->subFolders($fullPath, ['max_results' => 1]);
        $assets = $adminApi->assetsByAssetFolder($fullPath, ['max_results' => 1]);

        if (($subfolders['folders'] ?? []) !== [] || ($assets['resources'] ?? []) !== []) {
            throw new FolderNotEmptyException("Folder '{$path}' is not empty.");
        }

        $adminApi->deleteFolder($fullPath);
    }

    private function userFolderPath(User $user, string $path): string
    {
        if (preg_match(self::FOLDER_PATH_PATTERN, $path) !== 1) {
            throw new InvalidArgumentException("Invalid folder path '{$path}'.");
        }

        return $this->folderFor($user).'/'.$path;
    }

    /**
     * Whether a webhook request really comes from Cloudinary: `X-Cld-Signature` must be the hash of
     * the raw body + `X-Cld-Timestamp` + API secret, and the timestamp must not be older than `$validForSeconds`.
     */
    public function isValidNotificationSignature(string $body, ?string $timestamp, ?string $signature, int $validForSeconds = 7200): bool
    {
        if ($body === '' || $signature === null || $signature === '' || $timestamp === null || ! ctype_digit($timestamp)) {
            return false;
        }

        if (time() - (int) $timestamp > $validForSeconds) {
            return false;
        }

        $cloud = $this->cloudinary->configuration->cloud;

        $expectedSignature = Utils::sign($body.$timestamp, (string) $cloud->apiSecret, algo: $cloud->signatureAlgorithm);

        return hash_equals($expectedSignature, $signature);
    }

    /**
     * The user ID an uploaded asset belongs to, read from the folder it was uploaded into
     * (the user's root folder from {@see folderFor()} or one of its subfolders), or null for any other folder.
     */
    public function userIdFromFolder(string $folder): ?string
    {
        $prefix = $this->usersFolder().'/';

        if (! str_starts_with($folder, $prefix)) {
            return null;
        }

        $userId = Str::before(substr($folder, strlen($prefix)), '/');

        return Str::isUuid($userId) ? $userId : null;
    }

    /**
     * The path of an asset folder relative to the user's root folder: null for the root folder itself,
     * for folders outside it, and for folder names this API would not accept (created outside the app).
     */
    public function pathInUserFolder(User $user, string $folder): ?string
    {
        $prefix = $this->folderFor($user).'/';

        if (! str_starts_with($folder, $prefix)) {
            return null;
        }

        $path = substr($folder, strlen($prefix));

        return mb_strlen($path) <= 255 && preg_match(self::FOLDER_PATH_PATTERN, $path) === 1 ? $path : null;
    }

    private function usersFolder(): string
    {
        return trim($this->baseFolder, '/').'/users';
    }
}
