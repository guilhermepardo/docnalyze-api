<?php

namespace App\Http\Controllers\Api;

use App\Entities\File;
use App\Entities\User;
use App\Http\Controllers\Controller;
use App\Http\Requests\Cloudinary\UploadNotificationRequest;
use App\Services\Cloudinary\CloudinaryService;
use App\Services\Folders\FolderService;
use Doctrine\ORM\EntityManagerInterface;
use Illuminate\Http\JsonResponse;

/**
 * Receives Cloudinary's webhook once a client-side upload finishes and records the file for its owner.
 *
 * Cloudinary retries any delivery that does not get a 2xx response, so notifications this API has
 * nothing to do with (other notification types, uploads outside a user folder) are acknowledged with 200.
 */
class CloudinaryWebhookController extends Controller
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly CloudinaryService $cloudinary,
        private readonly FolderService $folders,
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

        if ($isNew) {
            $file = new File($user, $assetId);
            $this->em->persist($file);
        }

        // Folders created directly in Cloudinary are added to the user's folder tree here.
        $folderPath = $this->cloudinary->pathInUserFolder($user, $request->folder());
        $file->placeIn($folderPath === null ? null : $this->folders->findOrCreate($user, $folderPath));

        $file->updateFromUpload(
            publicId: $request->string('public_id')->toString(),
            resourceType: $request->string('resource_type')->toString(),
            originalFilename: $request->originalFilename(),
            format: $request->filled('format') ? $request->string('format')->toString() : null,
            bytes: $request->integer('bytes'),
            version: $request->integer('version'),
            secureUrl: $request->string('secure_url')->toString(),
        );

        $this->em->flush();

        return response()->json(['file' => $file], $isNew ? 201 : 200);
    }

    private function ignored(string $reason): JsonResponse
    {
        return response()->json(['status' => 'ignored', 'reason' => $reason]);
    }
}
