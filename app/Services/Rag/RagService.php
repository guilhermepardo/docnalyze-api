<?php

namespace App\Services\Rag;

use App\Entities\File;
use App\Jobs\DeleteFileChunks;
use App\Jobs\IngestFile;
use App\Services\Cloudinary\CloudinaryService;
use DateTimeImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * docnalyze-rag, the service that keeps the files' text as searchable chunks. It has its own queue, and reports how
 * each ingestion ended to `RagFileController`. Without its address (`services.rag.url`) nothing is sent and
 * files stay pending.
 */
class RagService
{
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

    /**
     * Call it once the file is saved.
     */
    public function queueIngestion(File $file): void
    {
        $this->queue(new IngestFile($file->getId()));
    }

    /**
     * Call it once the file is deleted.
     */
    public function queueDeletion(string $fileId): void
    {
        $this->queue(new DeleteFileChunks($fileId));
    }

    /**
     * A signed link to the file for docnalyze-rag, which expires after {@see DOWNLOAD_URL_TTL_SECONDS}.
     */
    public function downloadUrl(File $file): string
    {
        return $this->cloudinary->signedFileUrl($file, new DateTimeImmutable('+'.self::DOWNLOAD_URL_TTL_SECONDS.' seconds'));
    }

    /**
     * Add the files to docnalyze-rag's queue. It skips the ones that are already waiting there.
     *
     * @param  list<string>  $fileIds
     *
     * @throws ConnectionException|RequestException
     */
    public function ingest(array $fileIds): void
    {
        $this->request()->post('ingest', ['file_ids' => $fileIds])->throw();
    }

    /**
     * The files that have chunks.
     *
     * @return list<string>
     *
     * @throws ConnectionException|RequestException
     */
    public function indexedFileIds(): array
    {
        return $this->request()->get('files')->throw()->json('file_ids');
    }

    /**
     * @throws ConnectionException|RequestException
     */
    public function deleteChunks(string $fileId): void
    {
        $this->request()->delete('files/'.$fileId)->throw();
    }

    /**
     * A queue that is down is only reported: the file is already saved or deleted, and `files:sync` does the rest.
     */
    private function queue(ShouldQueue $job): void
    {
        if (! $this->isEnabled()) {
            return;
        }

        try {
            Bus::dispatch($job);
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function request(): PendingRequest
    {
        return Http::baseUrl((string) $this->url)->withToken((string) $this->token)->connectTimeout(5)->timeout(30)->acceptJson();
    }
}
