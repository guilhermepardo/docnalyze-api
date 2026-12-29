<?php

namespace App\Jobs;

use App\Services\Rag\RagService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Deletes a deleted file's chunks from docnalyze-rag right away. Tried once: `files:sync` deletes what is left behind.
 */
class DeleteFileChunks implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(public readonly string $fileId) {}

    public function handle(RagService $rag): void
    {
        $rag->deleteChunks($this->fileId);
    }
}
