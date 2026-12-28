<?php

namespace App\Services\Rag;

use App\Entities\File;
use App\Jobs\DeleteFileChunks;
use App\Jobs\IngestFile;
use App\Services\Cloudinary\CloudinaryService;
use DateTimeImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * docnalyze-rag, the service that keeps the files' text as searchable chunks. It is only called from queued
 * jobs. Without its address (`services.rag.url`) nothing is queued and files stay pending.
 */
class RagService
{
    /**
     * How long an ingestion's answer is waited for. Longer than docnalyze-rag's own deadline
     * (INGEST_DEADLINE_SECONDS, 540), after which it saves nothing, so an abandoned ingestion never lands late.
     */
    public const int INGEST_TIMEOUT_SECONDS = 570;

    private const int DOWNLOAD_URL_TTL_SECONDS = 300;

    public function __construct(
        private readonly CloudinaryService $cloudinary,
        private readonly ?string $url,
        private readonly ?string $token,
    ) {}

    public function isEnabled(): bool
    {
        return (string) $this->url !== '';
    }

    public function queueIngestion(File $file): void
    {
        if ($this->isEnabled()) {
            Bus::dispatch(new IngestFile($file->getId(), $file->getVersion()));
        }
    }

    /**
     * Call it once the file is deleted. A queue that is down is only reported: the file is already gone, and
     * chunks left behind are never found, because searches are limited to files that exist.
     */
    public function queueDeletion(string $fileId): void
    {
        if (! $this->isEnabled()) {
            return;
        }

        try {
            Bus::dispatch(new DeleteFileChunks($fileId));
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Index the file's current version, replacing the previous one, and wait for the result.
     *
     * @throws ConnectionException
     */
    public function ingest(File $file): Response
    {
        return $this->request()->timeout(self::INGEST_TIMEOUT_SECONDS)->post('ingest', [
            'file_id' => $file->getId(),
            'version' => $file->getVersion(),
            'url' => $this->cloudinary->signedFileUrl($file, new DateTimeImmutable('+'.self::DOWNLOAD_URL_TTL_SECONDS.' seconds')),
        ]);
    }

    /**
     * @throws ConnectionException
     */
    public function deleteChunks(string $fileId): Response
    {
        return $this->request()->timeout(30)->delete('files/'.$fileId);
    }

    private function request(): PendingRequest
    {
        return Http::baseUrl((string) $this->url)->withToken((string) $this->token)->connectTimeout(5)->acceptJson();
    }
}
