<?php

namespace App\Jobs;

use App\Services\Rag\RagService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Hands an uploaded file to docnalyze-rag right away. Tried once: the file stays pending until docnalyze-rag reports
 * how its ingestion ended, and `files:sync` sends pending files again.
 */
class IngestFile implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(public readonly string $fileId) {}

    public function handle(RagService $rag): void
    {
        $rag->ingest([$this->fileId]);
    }
}
