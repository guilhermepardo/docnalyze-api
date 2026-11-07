<?php

namespace App\Http\Controllers\Api;

use App\Entities\User;
use App\Http\Controllers\Controller;
use App\Http\Requests\Folders\CreateFolderRequest;
use App\Http\Requests\Folders\DeleteFolderRequest;
use App\Http\Requests\Folders\RenameFolderRequest;
use App\Services\Cloudinary\CloudinaryService;
use App\Services\Cloudinary\FolderNotEmptyException;
use Closure;
use Cloudinary\Api\Exception\AlreadyExists;
use Cloudinary\Api\Exception\NotFound;
use Cloudinary\Api\Exception\RateLimited;
use Illuminate\Http\JsonResponse;

/**
 * Folders live only in Cloudinary, under the authenticated user's root folder. Every path is
 * relative to that root, so users can only create, rename and delete folders they own.
 */
class FolderController extends Controller
{
    public function __construct(private readonly CloudinaryService $cloudinary) {}

    public function store(CreateFolderRequest $request): JsonResponse
    {
        $path = $request->string('path')->toString();

        return $this->callCloudinary(function () use ($path): JsonResponse {
            $this->cloudinary->createFolder($this->user(), $path);

            return response()->json(['folder' => $this->folder($path)], 201);
        });
    }

    public function update(RenameFolderRequest $request): JsonResponse
    {
        $path = $request->string('path')->toString();
        $newPath = $request->string('new_path')->toString();

        return $this->callCloudinary(function () use ($path, $newPath): JsonResponse {
            $this->cloudinary->renameFolder($this->user(), $path, $newPath);

            return response()->json(['folder' => $this->folder($newPath)]);
        });
    }

    public function destroy(DeleteFolderRequest $request): JsonResponse
    {
        $path = $request->string('path')->toString();

        return $this->callCloudinary(function () use ($path): JsonResponse {
            $this->cloudinary->deleteFolder($this->user(), $path);

            return response()->json(status: 204);
        });
    }

    /**
     * @param  Closure(): JsonResponse  $action
     */
    private function callCloudinary(Closure $action): JsonResponse
    {
        try {
            return $action();
        } catch (NotFound) {
            return response()->json(['message' => 'Folder not found.'], 404);
        } catch (AlreadyExists|FolderNotEmptyException $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        } catch (RateLimited) {
            return response()->json(['message' => 'Cloudinary rate limit reached. Try again later.'], 429);
        }
    }

    /**
     * @return array{path: string, name: string}
     */
    private function folder(string $path): array
    {
        return ['path' => $path, 'name' => basename($path)];
    }

    private function user(): User
    {
        /** @var User */
        return auth('api')->user();
    }
}
