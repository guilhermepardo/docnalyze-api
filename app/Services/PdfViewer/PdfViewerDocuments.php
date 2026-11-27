<?php

declare(strict_types=1);

namespace App\Services\PdfViewer;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * The documents open in the PDF Viewer server, by hashId. The API makes every hashId itself (random, so it
 * cannot be guessed from the file) and keeps one per file, so everyone viewing a file shares one cached copy:
 * `fileId -> hashId` finds the file's active document and `hashId -> {fileId, userId}` checks requests for it.
 *
 * A document opened with a password is kept apart, under a hashId of its own per user and file (`userId` set):
 * the server keeps the password with the cached document and never asks for it again, so sharing it would let
 * other users skip the password.
 *
 * Entries expire together with the server's cached document: both use the same sliding expiration, renewed
 * on every request for the document.
 */
class PdfViewerDocuments
{
    private const string DOCUMENT_KEY_PREFIX = 'pdfviewer-document:';

    private const string FILE_KEY_PREFIX = 'pdfviewer-file:';

    /** Random bytes in a hashId (43 URL-safe characters). */
    private const int HASH_ID_BYTES = 32;

    /** Tries to claim a hashId for a file whose active one keeps expiring under us; one is nearly always enough. */
    private const int MAX_CLAIM_ATTEMPTS = 3;

    /**
     * The hashId the file's document is cached under: the active one, or a new one claimed atomically, so
     * simultaneous first Loads of a file agree on one. With `$userId`, the user's own document of the file.
     */
    public function hashIdFor(string $fileId, ?string $userId = null): string
    {
        $fileKey = $this->fileKey($fileId, $userId);

        for ($attempt = 0; $attempt < self::MAX_CLAIM_ATTEMPTS; $attempt++) {
            $activeHashId = $this->store()->get($fileKey);

            if (is_string($activeHashId) && $activeHashId !== '') {
                return $activeHashId;
            }

            $newHashId = $this->newHashId();

            if ($this->store()->add($fileKey, $newHashId, $this->ttlSeconds())) {
                return $newHashId;
            }
        }

        throw new RuntimeException('Could not claim a PDF viewer hashId for the file.');
    }

    /**
     * Remember (or renew) that `$hashId` is the file's document; `$userId` for a user's own document.
     * The file keeps the hashId it has: one that replaced this hashId meanwhile is left alone.
     */
    public function remember(string $hashId, string $fileId, ?string $userId = null): void
    {
        $this->store()->put(self::DOCUMENT_KEY_PREFIX.$hashId, ['fileId' => $fileId, 'userId' => $userId], $this->ttlSeconds());

        $fileKey = $this->fileKey($fileId, $userId);
        $activeHashId = $this->store()->get($fileKey);

        if ($activeHashId === $hashId) {
            $this->store()->put($fileKey, $hashId, $this->ttlSeconds());
        } elseif ($activeHashId === null) {
            $this->store()->add($fileKey, $hashId, $this->ttlSeconds());
        }
    }

    /**
     * @return ?array{fileId: string, userId: ?string}
     */
    public function find(string $hashId): ?array
    {
        $entry = $this->store()->get(self::DOCUMENT_KEY_PREFIX.$hashId);

        if (! is_array($entry) || ! is_string($entry['fileId'] ?? null)) {
            return null;
        }

        $userId = $entry['userId'] ?? null;

        return is_string($userId) || $userId === null ? ['fileId' => $entry['fileId'], 'userId' => $userId] : null;
    }

    /** A new, unguessable hashId, made only of characters that need no encoding in JSON or URLs. */
    private function newHashId(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(self::HASH_ID_BYTES)), '+/', '-_'), '=');
    }

    private function fileKey(string $fileId, ?string $userId): string
    {
        return self::FILE_KEY_PREFIX.$fileId.($userId === null ? '' : ':user:'.$userId);
    }

    private function ttlSeconds(): int
    {
        return max(1, (int) config('services.pdfviewer.document_sliding_expiration_minutes')) * 60;
    }

    private function store(): Repository
    {
        $store = config('services.pdfviewer.cache_store');

        return Cache::store(is_string($store) && $store !== '' ? $store : null);
    }
}
