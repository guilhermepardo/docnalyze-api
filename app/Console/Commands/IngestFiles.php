<?php

namespace App\Console\Commands;

use App\Entities\File;
use App\Entities\IngestionStatus;
use App\Services\Rag\RagService;
use Doctrine\ORM\EntityManagerInterface;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('files:ingest {--all : Also index again the files that are already indexed or have no text}')]
#[Description('Make the failed files pending again, and send every pending file to docnalyze-rag')]
class IngestFiles extends Command
{
    public function handle(EntityManagerInterface $em, RagService $rag): int
    {
        if (! $rag->isEnabled()) {
            $this->error('Set DOCNALYZE_RAG_URL first.');

            return self::FAILURE;
        }

        $em->createQuery('UPDATE '.File::class.' file SET file.ingestionStatus = :pending, file.ingestionError = NULL WHERE file.ingestionStatus IN (:statuses)')
            ->setParameter('pending', IngestionStatus::Pending->value)
            ->setParameter('statuses', array_column($this->option('all') ? IngestionStatus::cases() : [IngestionStatus::Failed], 'value'))
            ->execute();

        return $this->call(SyncFiles::class);
    }
}
