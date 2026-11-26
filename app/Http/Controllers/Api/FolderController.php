<?php

namespace App\Http\Controllers\Api;

use App\Entities\File;
use App\Entities\Folder;
use App\Entities\User;
use App\Http\Controllers\Controller;
use App\Http\Requests\Folders\CreateFolderRequest;
use App\Http\Requests\Folders\DeleteFolderRequest;
use App\Http\Requests\Folders\ListFolderRequest;
use App\Http\Requests\Folders\RenameFolderRequest;
use App\Http\Requests\Folders\ShowFolderRequest;
use App\Services\Cloudinary\FolderNotEmptyException;
use App\Services\Folders\FolderAlreadyExistsException;
use App\Services\Folders\FolderNotFoundException;
use App\Services\Folders\FolderService;
use Closure;
use Cloudinary\Api\Exception\AlreadyExists;
use Cloudinary\Api\Exception\NotFound;
use Cloudinary\Api\Exception\RateLimited;
use Illuminate\Http\JsonResponse;

/**
 * The authenticated user's folder tree. Every path is relative to the user's root folder, so users
 * can only see and change folders they own.
 */
class FolderController extends Controller
{
    public function __construct(private readonly FolderService $folders) {}

    /**
     * Contents of the user's root folder; only its subfolders with `type=folder`.
     */
    public function index(ListFolderRequest $request): JsonResponse
    {
        return response()->json($this->contents(null, $request->foldersOnly()));
    }

    /**
     * A folder with its direct subfolders and files (only subfolders with `type=folder`). A path
     * that does not exist is listed as empty.
     */
    public function show(ShowFolderRequest $request): JsonResponse
    {
        $folder = $this->folders->find($this->user(), $request->string('path')->toString());

        if ($folder === null) {
            return response()->json(['folder' => null, 'items' => []]);
        }

        return response()->json($this->contents($folder, $request->foldersOnly()));
    }

    public function store(CreateFolderRequest $request): JsonResponse
    {
        $path = $request->string('path')->toString();

        return $this->handleFolderErrors(fn (): JsonResponse => response()->json(
            ['folder' => $this->folders->create($this->user(), $path)],
            201,
        ));
    }

    public function update(RenameFolderRequest $request): JsonResponse
    {
        $path = $request->string('path')->toString();
        $newPath = $request->string('new_path')->toString();

        return $this->handleFolderErrors(fn (): JsonResponse => response()->json(
            ['folder' => $this->folders->rename($this->user(), $path, $newPath)],
        ));
    }

    public function destroy(DeleteFolderRequest $request): JsonResponse
    {
        $path = $request->string('path')->toString();

        return $this->handleFolderErrors(function () use ($path): JsonResponse {
            $this->folders->delete($this->user(), $path);

            return response()->json(status: 204);
        });
    }

    /**
     * A folder (null for the root folder) and its direct subfolders and files in one list: folders
     * first, then files, each sorted by name. Every item has a `type` (`folder` or `file`), a `name`
     * and a `last_interaction` (null when nobody has interacted with it yet).
     *
     * @param  bool  $foldersOnly  Leave files out: they are not even queried.
     * @return array{folder: ?Folder, items: list<array<string, mixed>>}
     */
    private function contents(?Folder $folder, bool $foldersOnly = false): array
    {
        $subfolders = $this->folders->subfoldersOf($this->user(), $folder);
        $files = $foldersOnly ? [] : $this->folders->filesIn($this->user(), $folder);
        $lastInteractions = $this->folders->lastInteractions($subfolders, $files);

        $folderItems = array_map(
            fn (Folder $subfolder): array => [
                'type' => 'folder',
                ...$subfolder->jsonSerialize(),
                'last_interaction' => $lastInteractions[$subfolder->getId()] ?? null,
            ],
            $subfolders,
        );

        $fileItems = array_map(
            fn (File $file): array => [
                'type' => 'file',
                'name' => $file->getOriginalFilename(),
                ...$file->jsonSerialize(),
                'last_interaction' => $lastInteractions[$file->getId()] ?? null,
            ],
            $files,
        );

        return [
            'folder' => $folder,
            'items' => [...$folderItems, ...$fileItems],
        ];
    }

    /**
     * @param  Closure(): JsonResponse  $action
     */
    private function handleFolderErrors(Closure $action): JsonResponse
    {
        try {
            return $action();
        } catch (FolderNotFoundException|NotFound) {
            return response()->json(['message' => 'Folder not found.'], 404);
        } catch (FolderAlreadyExistsException|AlreadyExists|FolderNotEmptyException $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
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
