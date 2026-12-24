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
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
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

    /** File formats users may upload: only PDF. Word files uploaded before this limit can still be opened. */
    public const array ALLOWED_FORMATS = ['pdf'];

    /** Largest file accepted, in bytes (20 MB). Checked when the upload webhook arrives. */
    public const int MAX_FILE_BYTES = 20 * 1024 * 1024;

    /** Delivery type of new uploads: assets can only be fetched through signed URLs. */
    public const string DELIVERY_TYPE = 'authenticated';

    /** How long an upload signature can be used. */
    public const int UPLOAD_SIGNATURE_TTL_SECONDS = 600;

    /** How long the signed URL {@see downloadFile()} fetches a file through stays valid. */
    private const int DOWNLOAD_URL_TTL_SECONDS = 60;

    private const int DOWNLOAD_TIMEOUT_SECONDS = 30;

    /** Cloudinary accepts a signed timestamp for one hour; this is not configurable. */
    private const int CLOUDINARY_SIGNATURE_VALIDITY_SECONDS = 3600;

    /**
     * Signed parameters that let the frontend upload exactly one file directly to Cloudinary,
     * restricted to the user's own folder. Everything that matters is signed, so the client cannot change it:
     *
     * - `public_id` is a new random ID, so the signature cannot write to any other asset, and
     *   `overwrite=false` keeps a reused signature from replacing the file it uploaded.
     * - `type=authenticated` keeps the asset from being delivered publicly ({@see signedFileUrl()}).
     * - `allowed_formats` and the fixed resource type in `upload_url` (`image` for PDFs, `raw` for Office files)
     *   make Cloudinary reject any other kind of file. The size limit is checked by the upload webhook.
     * - The timestamp is backdated so Cloudinary rejects the signature after {@see UPLOAD_SIGNATURE_TTL_SECONDS}
     *   instead of its fixed hour.
     *
     * `raw` assets have no format, so their public ID keeps the file extension (the viewers rely on it).
     *
     * @param  string  $filename  Name of the file to upload; its extension must be one of {@see ALLOWED_FORMATS}.
     * @param  ?string  $path  Folder to upload into, relative to the user's root folder; null for the root folder.
     * @return array{upload_url: string, expires_at: string, fields: array{allowed_formats: string, api_key: string, folder: string, overwrite: string, public_id: string, signature: string, timestamp: int, type: string}}
     *
     * @throws InvalidArgumentException When the file extension is not allowed.
     */
    public function createUploadSignature(User $user, string $filename, ?string $path = null): array
    {
        $format = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

        if (! in_array($format, self::ALLOWED_FORMATS, true)) {
            throw new InvalidArgumentException("File format '{$format}' is not allowed.");
        }

        $cloud = $this->cloudinary->configuration->cloud;
        $resourceType = self::resourceTypeFor($format);
        $timestamp = time() - (self::CLOUDINARY_SIGNATURE_VALIDITY_SECONDS - self::UPLOAD_SIGNATURE_TTL_SECONDS);

        $signedParameters = [
            'allowed_formats' => $format,
            'folder' => $path === null ? $this->folderFor($user) : $this->userFolderPath($user, $path),
            'overwrite' => 'false',
            'public_id' => $resourceType === 'raw' ? Str::uuid7()->toString().'.'.$format : Str::uuid7()->toString(),
            'timestamp' => $timestamp,
            'type' => self::DELIVERY_TYPE,
        ];

        $signature = ApiUtils::signParameters(
            $signedParameters,
            (string) $cloud->apiSecret,
            $cloud->signatureAlgorithm,
            $cloud->signatureVersion,
        );

        return [
            'upload_url' => "https://api.cloudinary.com/v1_1/{$cloud->cloudName}/{$resourceType}/upload",
            'expires_at' => date(DATE_ATOM, $timestamp + self::CLOUDINARY_SIGNATURE_VALIDITY_SECONDS),
            'fields' => [
                ...$signedParameters,
                'api_key' => (string) $cloud->apiKey,
                'signature' => $signature,
            ],
        ];
    }

    /**
     * Why an uploaded asset breaks the upload policy, or null when it is acceptable: it must be an
     * authenticated asset of an allowed format, stored under the resource type that format uploads as,
     * and no larger than {@see MAX_FILE_BYTES}.
     */
    public function uploadPolicyViolation(string $resourceType, string $type, ?string $format, string $publicId, int $bytes): ?string
    {
        if ($type !== self::DELIVERY_TYPE) {
            return "Delivery type '{$type}' is not allowed.";
        }

        // Cloudinary reports no format for `raw` assets: the public ID keeps the file extension.
        $format = strtolower($resourceType === 'raw' ? pathinfo($publicId, PATHINFO_EXTENSION) : (string) $format);

        if (! in_array($format, self::ALLOWED_FORMATS, true) || self::resourceTypeFor($format) !== $resourceType) {
            return "File format '{$format}' is not allowed.";
        }

        if ($bytes > self::MAX_FILE_BYTES) {
            return 'The file is larger than '.(self::MAX_FILE_BYTES / 1024 / 1024).' MB.';
        }

        return null;
    }

    /**
     * Delete an asset from Cloudinary (and from the CDN cache).
     *
     * @return string Cloudinary's result: `ok`, or `not found` for an asset that is already gone.
     */
    public function destroyAsset(string $publicId, string $resourceType, string $type): string
    {
        $response = $this->cloudinary->uploadApi()->destroy($publicId, [
            'resource_type' => $resourceType,
            'type' => $type,
            'invalidate' => true,
        ]);

        return (string) ($response['result'] ?? '');
    }

    /**
     * PDFs upload as `image` assets (Cloudinary can render their pages); Office documents as `raw`.
     */
    private static function resourceTypeFor(string $format): string
    {
        return $format === 'pdf' ? 'image' : 'raw';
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
                'type' => $file->getDeliveryType(),
                'expires_at' => $expiresAt->getTimestamp(),
            ],
        );
    }

    /**
     * The file's contents, fetched server side through a signed URL that expires after
     * {@see DOWNLOAD_URL_TTL_SECONDS}, so the URL never leaves the API.
     *
     * @throws FileDownloadException When Cloudinary cannot be reached or does not return the file.
     */
    public function downloadFile(File $file): string
    {
        $url = $this->signedFileUrl($file, new DateTimeImmutable('+'.self::DOWNLOAD_URL_TTL_SECONDS.' seconds'));

        try {
            $response = Http::timeout(self::DOWNLOAD_TIMEOUT_SECONDS)->get($url);
        } catch (ConnectionException $e) {
            throw new FileDownloadException("File {$file->getId()} could not be downloaded.", previous: $e);
        }

        if (! $response->successful()) {
            throw new FileDownloadException("File {$file->getId()} could not be downloaded (HTTP {$response->status()}).");
        }

        return $response->body();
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
            'type' => $file->getDeliveryType(),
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
