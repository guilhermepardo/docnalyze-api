<?php

namespace App\Console\Commands;

use App\Entities\File;
use App\Entities\IngestionStatus;
use App\Services\Rag\RagService;
use Doctrine\ORM\EntityManagerInterface;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;

/**
 * Runs every 5 minutes (routes/console.php), to repair whatever was lost while this API, docnalyze-rag or a queue was
 * down. This database says which files should be indexed, so it is always the one that is followed.
 */
#[Signature('files:sync')]
#[Description('Send the pending files to docnalyze-rag, and delete its chunks of files that no longer exist')]
class SyncFiles extends Command
{
    private const int BATCH_SIZE = 1000;

    public function handle(EntityManagerInterface $em, RagService $rag): int
    {
        if (! $rag->isEnabled()) {
            return self::SUCCESS;
        }

        try {
            // Before looking up the files here: one uploaded in between is then never taken for a deleted one.
            $deleted = $this->withoutExisting($em, $rag->indexedFileIds());

            $pending = $em->createQuery('SELECT file.id FROM '.File::class.' file WHERE file.ingestionStatus = :pending ORDER BY file.id')
                ->setParameter('pending', IngestionStatus::Pending->value)
                ->getSingleColumnResult();

            foreach (array_chunk($pending, self::BATCH_SIZE) as $fileIds) {
                $rag->ingest($fileIds);
            }

            foreach ($deleted as $fileId) {
                $rag->deleteChunks($fileId);
            }
        } catch (ConnectionException|RequestException $e) {
            $this->error('docnalyze-rag is not available, the next sync tries again: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info(count($pending).' pending files sent, chunks of '.count($deleted).' deleted files removed.');

        return self::SUCCESS;
    }

    /**
     * @param  list<string>  $fileIds
     * @return list<string>
     */
    private function withoutExisting(EntityManagerInterface $em, array $fileIds): array
    {
        $existing = [];

        foreach (array_chunk($fileIds, self::BATCH_SIZE) as $batch) {
            array_push($existing, ...$em->createQuery('SELECT file.id FROM '.File::class.' file WHERE file.id IN (:ids)')
                ->setParameter('ids', $batch)
                ->getSingleColumnResult());
        }

        return array_values(array_diff($fileIds, $existing));
    }
}
