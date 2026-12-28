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
#[Description('Queue the ingestion of the files that are pending or failed')]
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

        $em->clear();
        $files = $em->getRepository(File::class)->findBy(['ingestionStatus' => IngestionStatus::Pending]);

        foreach ($files as $file) {
            $rag->queueIngestion($file);
        }

        $this->info(count($files).' files queued.');

        return self::SUCCESS;
    }
}
