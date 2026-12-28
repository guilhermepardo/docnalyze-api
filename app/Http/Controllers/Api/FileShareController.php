<?php

namespace App\Http\Controllers\Api;

use App\Entities\ActivityType;
use App\Entities\File;
use App\Entities\FileShare;
use App\Entities\User;
use App\Events\FileShareChanged;
use App\Http\Controllers\Controller;
use App\Http\Requests\Files\ShareFileRequest;
use App\Jobs\SendFileSharedEmail;
use App\Services\Activities\ActivityService;
use App\Services\Notifications\NotificationService;
use App\Services\Users\ContactService;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Bus;
use Throwable;

/**
 * Who can view a file besides its owner. Only the owner manages a file's shares; users it is shared
 * with open it by its ID through the viewer proxies (see {@see SyncfusionProxyController}).
 */
class FileShareController extends Controller
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ContactService $contacts,
        private readonly ActivityService $activities,
        private readonly NotificationService $notifications,
    ) {}

    /**
     * Users one of the owner's files is shared with, oldest share first.
     */
    public function index(string $fileId): JsonResponse
    {
        $file = $this->findOwnFile($fileId);

        if ($file === null) {
            return response()->json(['message' => 'File not found.'], 404);
        }

        return response()->json([
            'shares' => array_values($this->em->getRepository(FileShare::class)->findBy(['file' => $file], ['createdAt' => 'ASC'])),
        ]);
    }

    public function store(ShareFileRequest $request, string $fileId): JsonResponse
    {
        $file = $this->findOwnFile($fileId);

        if ($file === null) {
            return response()->json(['message' => 'File not found.'], 404);
        }

        /** @var User $recipient */
        $recipient = $this->em->getRepository(User::class)->findOneBy(['email' => $request->string('email')->toString()]);

        if ($recipient->getId() === $this->user()->getId()) {
            return response()->json(['message' => 'You cannot share a file with yourself.'], 422);
        }

        if ($this->em->getRepository(FileShare::class)->findOneBy(['file' => $file, 'user' => $recipient]) !== null) {
            return response()->json(['message' => 'The file is already shared with this user.'], 409);
        }

        $share = new FileShare($file, $recipient);

        try {
            $this->em->persist($share);
            // Sharing is a file action: it puts the file at the top of both users' Recent files.
            $this->activities->record(ActivityType::FileShared, $file->getUser(), $file, $recipient);
            // Sharing a file makes the two users contacts of each other (kept after unsharing).
            $this->contacts->connect($file->getUser(), $recipient);
            $this->notifications->fileShared($file, $recipient);
            $this->em->flush();
        } catch (UniqueConstraintViolationException) {
            return response()->json(['message' => 'The file is already shared with this user.'], 409);
        }

        $this->notifyRecipient(new FileShareChanged($recipient->getId(), $file->getId(), FileShareChanged::ACTION_SHARED));
        $this->notifications->broadcastChange([$recipient->getId()], $file);
        $this->emailRecipient(new SendFileSharedEmail($file->getId(), $recipient->getId()));

        return response()->json(['share' => $share], 201);
    }

    /**
     * Revoke a user's access to one of the owner's files. Signed URLs already handed out stay valid until they expire.
     */
    public function destroy(string $fileId, string $userId): JsonResponse
    {
        $file = $this->findOwnFile($fileId);
        $share = $file === null ? null : $this->em->getRepository(FileShare::class)->findOneBy(['file' => $file, 'user' => $userId]);

        if ($share === null) {
            return response()->json(['message' => 'Share not found.'], 404);
        }

        $this->em->wrapInTransaction(function () use ($file, $share): void {
            $this->em->remove($share);
            // Like sharing, removing access is a file action: it puts the file at the top of the owner's Recent files.
            $this->activities->record(ActivityType::FileUnshared, $file->getUser(), $file, $share->getUser());
            $this->notifications->deleteForUser($file, $share->getUser());
        });

        $this->notifyRecipient(new FileShareChanged($share->getUser()->getId(), $file->getId(), FileShareChanged::ACTION_UNSHARED));
        $this->notifications->broadcastChange([$share->getUser()->getId()], $file);

        return response()->json(status: 204);
    }

    /**
     * Files other users shared with the authenticated user, newest share first. They are viewed through
     * signed URLs only, so access ends when the share is revoked (once handed-out URLs expire).
     */
    public function sharedWithMe(): JsonResponse
    {
        $shares = $this->em->getRepository(FileShare::class)->findBy(['user' => $this->user()], ['createdAt' => 'DESC']);

        return response()->json([
            'files' => array_map(function (FileShare $share): array {
                $file = $share->getFile();
                $owner = $file->getUser();

                return [
                    ...$file->toArrayForRecipient(),
                    'owner' => ['id' => $owner->getId(), 'first_name' => $owner->getFirstName(), 'last_name' => $owner->getLastName(), 'email' => $owner->getEmail()],
                    'shared_at' => $share->getCreatedAt()->format(DATE_ATOM),
                ];
            }, $shares),
        ]);
    }

    /**
     * Broadcasts the change once it is saved. A failed broadcast (the WebSocket server is down) is
     * only reported: the share was changed, and the recipient sees it the next time their list loads.
     */
    private function notifyRecipient(FileShareChanged $event): void
    {
        try {
            broadcast($event);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Queues the email once the share is saved; a queue worker sends it (retrying if the mail provider
     * fails). A failure to queue it is only reported: the file is shared, and the recipient still
     * finds it in their Recent files.
     */
    private function emailRecipient(SendFileSharedEmail $job): void
    {
        try {
            Bus::dispatch($job);
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function findOwnFile(string $fileId): ?File
    {
        return $this->em->getRepository(File::class)->findOneBy(['id' => $fileId, 'user' => $this->user()]);
    }

    private function user(): User
    {
        /** @var User */
        return auth('api')->user();
    }
}
