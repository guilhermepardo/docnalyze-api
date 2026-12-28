<?php

namespace App\Jobs;

use App\Entities\File;
use App\Entities\IngestionStatus;
use App\Services\Rag\RagService;
use DateTimeInterface;
use Doctrine\ORM\EntityManagerInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use RuntimeException;
use Throwable;

/**
 * Has docnalyze-rag index one version of a file, and saves how it went as the file's ingestion status. It has
 * its own queue and workers, because it waits for the whole ingestion.
 *
 * It does nothing when the file was deleted, uploaded again (which queues another job) or already ingested, so
 * queueing it twice is harmless.
 *
 * The time limits go up in this order, so an attempt is always over before the next one starts: docnalyze-rag's
 * deadline (540 s), the request (570), the worker (600), the lock (660) and the queue's `retry_after` (720).
 */
class IngestFile implements ShouldQueue
{
    use Queueable;

    public const int LOCK_SECONDS = 660;

    /** The error of a file whose job gave up, which `files:requeue` queues again. */
    public const string UNAVAILABLE = 'The ingestion service was not available.';

    public int $timeout = 600;

    /** Waiting for the lock or for Workers AI's daily quota is not an error, so only errors are counted. */
    public int $maxExceptions = 5;

    public function __construct(
        public readonly string $fileId,
        public readonly int $version,
    ) {
        $this->onConnection('ingestion');
    }

    /** How `files:requeue` recognises, in the queue, the job of a file's version. */
    public function displayName(): string
    {
        return self::class.":{$this->fileId}:{$this->version}";
    }

    /**
     * One job per file at a time, {@see DeleteFileChunks} included.
     */
    public static function lock(string $fileId): WithoutOverlapping
    {
        return (new WithoutOverlapping('file-chunks:'.$fileId))->shared()->releaseAfter(30)->expireAfter(self::LOCK_SECONDS);
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [self::lock($this->fileId)];
    }

    /** Long enough for a large batch of files to wait for a few daily quotas. */
    public function retryUntil(): DateTimeInterface
    {
        return now()->addWeek();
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

    public function handle(EntityManagerInterface $em, RagService $rag): void
    {
        // A long-running worker keeps the entity manager between jobs: start from fresh data.
        $em->clear();
        $file = $em->find(File::class, $this->fileId);

        if ($file === null || $file->getVersion() !== $this->version || $file->getIngestionStatus() !== IngestionStatus::Pending) {
            return;
        }

        $response = $rag->ingest($file);
        $message = $response->json('message');

        if ($response->ok()) {
            $this->finish($em, IngestionStatus::from($response->json('status')));
        } elseif ($response->unprocessableEntity() && is_string($message)) {
            $this->finish($em, IngestionStatus::Failed, $message);
        } elseif ($response->status() === 503 && (int) $response->header('Retry-After') > 0) {
            $this->release((int) $response->header('Retry-After'));
        } elseif (! $response->conflict()) { // A conflict: a newer version is already indexed.
            throw new RuntimeException("docnalyze-rag did not ingest file {$this->fileId} (HTTP {$response->status()}): ".(is_string($message) ? $message : 'no message'));
        }
    }

    public function failed(?Throwable $e): void
    {
        $this->finish(app(EntityManagerInterface::class), IngestionStatus::Failed, self::UNAVAILABLE);
    }

    /**
     * A single UPDATE, limited to this version, instead of saving the entity: the file may have been uploaded
     * again, moved or deleted during the ingestion, and this must not count as a change to the file.
     */
    private function finish(EntityManagerInterface $em, IngestionStatus $status, ?string $error = null): void
    {
        $em->createQuery('UPDATE '.File::class.' file SET file.ingestionStatus = :status, file.ingestionError = :error WHERE file.id = :id AND file.version = :version')
            ->setParameters(['status' => $status->value, 'error' => $error === null ? null : mb_substr($error, 0, 255), 'id' => $this->fileId, 'version' => $this->version])
            ->execute();
    }
}
