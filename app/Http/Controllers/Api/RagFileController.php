<?php

namespace App\Http\Controllers\Api;

use App\Entities\File;
use App\Http\Controllers\Controller;
use App\Http\Requests\Rag\ReportIngestionRequest;
use App\Services\Rag\RagService;
use Doctrine\ORM\EntityManagerInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/**
 * What docnalyze-rag calls while it ingests a file. It is not a user, so it reaches every file.
 */
class RagFileController extends Controller
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly RagService $rag,
    ) {}

    /**
     * A new short-lived link to the file. A deleted file is 410 and not 404, which a wrong address also answers:
     * docnalyze-rag drops the file only when it is really gone.
     */
    public function downloadUrl(string $fileId): JsonResponse
    {
        $file = $this->em->find(File::class, $fileId);

        if ($file === null) {
            return response()->json(['message' => 'The file was deleted.'], 410);
        }

        return response()->json(['url' => $this->rag->downloadUrl($file)]);
    }

    /**
     * Save how the ingestion ended. The answer is the same for a deleted file: there is nothing left to report.
     *
     * A single UPDATE instead of saving the entity: this must not count as a change to the file.
     */
    public function reportIngestion(ReportIngestionRequest $request, string $fileId): Response
    {
        $this->em->createQuery('UPDATE '.File::class.' file SET file.ingestionStatus = :status, file.ingestionError = :error WHERE file.id = :id')
            ->setParameters(['status' => $request->status()->value, 'error' => $request->error(), 'id' => $fileId])
            ->execute();

        return response()->noContent();
    }
}
