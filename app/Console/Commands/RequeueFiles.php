<?php

namespace App\Console\Commands;

use App\Entities\File;
use App\Entities\IngestionStatus;
use App\Jobs\IngestFile;
use App\Services\Rag\RagService;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Queue;

/**
 * Runs every 15 minutes (routes/console.php), for the files whose ingestion would otherwise never finish: their job
 * was lost, for example in a Redis crash, or gave up because docnalyze-rag was down for too long.
 */
#[Signature('files:requeue')]
#[Description('Queue again the ingestion of recent files that lost their job or failed because docnalyze-rag was unavailable')]
class RequeueFiles extends Command
{
    /** Since the file last changed. A file that keeps failing is not tried forever: `files:ingest` still queues it. */
    public const int MAX_AGE_DAYS = 7;

    public function handle(EntityManagerInterface $em, RagService $rag): int
    {
        if (! $rag->isEnabled()) {
            return self::SUCCESS;
        }

        /** @var list<File> $files */
        $files = $em->createQuery('SELECT file FROM '.File::class.' file WHERE file.updatedAt > :since AND (file.ingestionStatus = :pending OR (file.ingestionStatus = :failed AND file.ingestionError = :unavailable))')
            ->setParameter('since', new DateTimeImmutable('-'.self::MAX_AGE_DAYS.' days'))
            ->setParameter('pending', IngestionStatus::Pending->value)
            ->setParameter('failed', IngestionStatus::Failed->value)
            ->setParameter('unavailable', IngestFile::UNAVAILABLE)
            ->getResult();

        // Read after the files: a job that finishes in between only means one more job, which finds nothing to do.
        $queue = Queue::connection('ingestion');
        $queued = $queue->pendingJobs()->concat($queue->delayedJobs())->concat($queue->reservedJobs())->pluck('name')->flip();

        $count = 0;
        foreach ($files as $file) {
            if ($queued->has((new IngestFile($file->getId(), $file->getVersion()))->displayName())) {
                continue;
            }

            // Only this version, and without counting as a change to the file.
            $em->createQuery('UPDATE '.File::class.' file SET file.ingestionStatus = :pending, file.ingestionError = NULL WHERE file.id = :id AND file.version = :version AND file.ingestionStatus = :failed')
                ->setParameters(['pending' => IngestionStatus::Pending->value, 'failed' => IngestionStatus::Failed->value, 'id' => $file->getId(), 'version' => $file->getVersion()])
                ->execute();
            $rag->queueIngestion($file);
            $count++;
        }

        $this->info($count.' files queued again.');

        return self::SUCCESS;
    }
}
