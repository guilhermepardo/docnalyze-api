<?php

namespace App\Http\Controllers\Api;

use App\Entities\File;
use App\Entities\User;
use App\Http\Controllers\Controller;
use App\Http\Requests\Files\MoveFileRequest;
use App\Http\Requests\Files\UploadSignatureRequest;
use App\Services\Cloudinary\CloudinaryService;
use App\Services\Folders\FolderNotFoundException;
use App\Services\Folders\FolderService;
use Cloudinary\Api\Exception\NotFound;
use Cloudinary\Api\Exception\RateLimited;
use Doctrine\ORM\EntityManagerInterface;
use Illuminate\Http\JsonResponse;

class FileController extends Controller
{
    public function __construct(
        private readonly CloudinaryService $cloudinary,
        private readonly FolderService $folders,
        private readonly EntityManagerInterface $em,
    ) {}

    public function uploadSignature(UploadSignatureRequest $request): JsonResponse
    {
        $user = $this->user();
        $path = $request->filled('folder') ? $request->string('folder')->toString() : null;

        if ($path !== null && $this->folders->find($user, $path) === null) {
            return response()->json(['message' => 'Folder not found.'], 404);
        }

        return response()->json($this->cloudinary->createUploadSignature($user, $path));
    }

    /**
     * Move one of the user's files into another folder, or to the root folder when `folder` is null.
     */
    public function move(MoveFileRequest $request, string $fileId): JsonResponse
    {
        $file = $this->em->getRepository(File::class)->findOneBy(['id' => $fileId, 'user' => $this->user()]);

        if ($file === null) {
            return response()->json(['message' => 'File not found.'], 404);
        }

        $path = $request->filled('folder') ? $request->string('folder')->toString() : null;

        try {
            return response()->json(['file' => $this->folders->moveFile($file, $path)]);
        } catch (FolderNotFoundException) {
            return response()->json(['message' => 'Folder not found.'], 404);
        } catch (NotFound) {
            return response()->json(['message' => 'File not found in Cloudinary.'], 404);
        } catch (RateLimited) {
            return response()->json(['message' => 'Cloudinary rate limit reached. Try again later.'], 429);
        }
    }

    private function user(): User
    {
        /** @var User */
        return auth('api')->user();
    }
}
