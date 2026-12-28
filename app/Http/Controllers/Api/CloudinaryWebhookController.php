<?php

namespace App\Http\Controllers\Api;

use App\Entities\File;
use App\Entities\IngestionStatus;
use App\Entities\User;
use App\Events\FileUploadProcessed;
use App\Http\Controllers\Controller;
use App\Http\Requests\Cloudinary\UploadNotificationRequest;
use App\Jobs\DeleteRejectedUpload;
use App\Services\Cloudinary\CloudinaryService;
use App\Services\Folders\FolderService;
use App\Services\Rag\RagService;
use Doctrine\ORM\EntityManagerInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Bus;
use Throwable;

/**
 * Receives Cloudinary's webhook once a client-side upload finishes and records the file for its owner.
 *
 * Cloudinary retries any delivery that does not get a 2xx response, so notifications this API has
 * nothing to do with (other notification types, uploads outside a user folder) are acknowledged with 200.
 *
 * Uploads that break the upload policy (see {@see CloudinaryService::uploadPolicyViolation()}) are deleted
 * from Cloudinary by a queued job ({@see DeleteRejectedUpload}) and not recorded: the upload signature limits
 * what can be uploaded, and this is the server-side check for whatever it cannot (the file size) or a
 * misconfigured client got through.
 *
 * Either way the owner is told over their private WebSocket channel ({@see FileUploadProcessed}), so the
 * upload's status can change from processing to processed or rejected in their browser.
 */
class CloudinaryWebhookController extends Controller
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly CloudinaryService $cloudinary,
        private readonly FolderService $folders,
        private readonly RagService $rag,
    ) {}

    public function __invoke(UploadNotificationRequest $request): JsonResponse
    {
        if (! $request->isUpload()) {
            return $this->ignored('Not an upload notification.');
        }

        $userId = $this->cloudinary->userIdFromFolder($request->folder());
        $user = $userId === null ? null : $this->em->find(User::class, $userId);

        if ($user === null) {
            return $this->ignored('The asset is not in a user folder.');
        }

        $assetId = $request->string('asset_id')->toString();
        $file = $this->em->getRepository(File::class)->findOneBy(['assetId' => $assetId]);
        $isNew = $file === null;

        $publicId = $request->string('public_id')->toString();
        $resourceType = $request->string('resource_type')->toString();
        $deliveryType = $request->string('type')->toString();
        $format = $request->filled('format') ? $request->string('format')->toString() : null;
        $violation = $this->cloudinary->uploadPolicyViolation($resourceType, $deliveryType, $format, $publicId, $request->integer('bytes'));

        if ($violation !== null) {
            // Queued before anything else changes: if the queue is down the webhook fails, and Cloudinary delivers it again.
            Bus::dispatch(new DeleteRejectedUpload($publicId, $resourceType, $deliveryType));

            if (! $isNew) {
                $this->em->remove($file);
                $this->em->flush();
                $this->rag->queueDeletion($file->getId());
            }

            $this->notifyUploader(FileUploadProcessed::rejected($user->getId(), $publicId, $violation));

            return response()->json(['status' => 'rejected', 'reason' => $violation]);
        }

        if ($isNew) {
            $file = new File($user, $assetId);
            $this->em->persist($file);
        }

        // Folders created directly in Cloudinary are added to the user's folder tree here.
        $folderPath = $this->cloudinary->pathInUserFolder($user, $request->folder());
        $file->placeIn($folderPath === null ? null : $this->folders->findOrCreate($user, $folderPath));

        $file->updateFromUpload(
            publicId: $publicId,
            resourceType: $resourceType,
            deliveryType: $deliveryType,
            originalFilename: $request->originalFilename(),
            format: $format,
            bytes: $request->integer('bytes'),
            version: $request->integer('version'),
            secureUrl: $request->string('secure_url')->toString(),
        );

        $this->em->flush();

        // If the queue is down the webhook fails, and Cloudinary's next delivery queues it: the file is still pending.
        if ($file->getIngestionStatus() === IngestionStatus::Pending) {
            $this->rag->queueIngestion($file);
        }

        $this->notifyUploader(FileUploadProcessed::processed($file));

        return response()->json(['file' => $file], $isNew ? 201 : 200);
    }

    /**
     * Broadcasts the upload's outcome once it is saved. A failed broadcast (the WebSocket server is down) is
     * only reported: the webhook's work is done, and failing it would make Cloudinary deliver it again.
     */
    private function notifyUploader(FileUploadProcessed $event): void
    {
        try {
            broadcast($event);
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function ignored(string $reason): JsonResponse
    {
        return response()->json(['status' => 'ignored', 'reason' => $reason]);
    }
}
