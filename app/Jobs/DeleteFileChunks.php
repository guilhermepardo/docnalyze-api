<?php

namespace App\Jobs;

use App\Services\Rag\RagService;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;

/**
 * Deletes a deleted file's chunks from docnalyze-rag. It waits for an ingestion of the file that is running
 * ({@see IngestFile::lock()}); one that starts later finds no file and does nothing.
 */
class DeleteFileChunks implements ShouldQueue
{
    use Queueable;

    public int $timeout = 60;

    /** Waiting for the lock is not an error, so only errors are counted. */
    public int $maxExceptions = 5;

    public function __construct(public readonly string $fileId)
    {
        $this->onConnection('ingestion');
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [IngestFile::lock($this->fileId)];
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addDay();
    }

    /**
     * Seconds to wait before each retry.
     *
     * @return list<int>
     */
    public function backoff(): array
    {
        return [30, 120, 600, 1800];
    }

    public function handle(RagService $rag): void
    {
        $response = $rag->deleteChunks($this->fileId);

        if (! $response->successful()) {
            throw new RuntimeException("docnalyze-rag did not delete the chunks of file {$this->fileId} (HTTP {$response->status()}).");
        }
    }
}
