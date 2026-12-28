<?php

namespace App\Http\Controllers\Api;

use App\Entities\User;
use App\Http\Controllers\Controller;
use App\Http\Requests\Notifications\ListNotificationsRequest;
use App\Services\Notifications\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/**
 * The signed-in user's own notifications; another user's are answered like ones that do not exist.
 */
class NotificationController extends Controller
{
    public function __construct(private readonly NotificationService $notifications) {}

    /**
     * One page, newest first, whether there are older ones, and how many are unread of all of them.
     */
    public function index(ListNotificationsRequest $request): JsonResponse
    {
        return response()->json([
            ...$this->notifications->page($this->user(), $request->before()),
            'unread_count' => $this->notifications->unreadCount($this->user()),
        ]);
    }

    public function read(string $notificationId): JsonResponse|Response
    {
        if (! $this->notifications->markAsRead($this->user(), $notificationId)) {
            return response()->json(['message' => 'Notification not found.'], 404);
        }

        return response()->noContent();
    }

    public function readAll(): Response
    {
        $this->notifications->markAllAsRead($this->user());

        return response()->noContent();
    }

    private function user(): User
    {
        /** @var User */
        return auth('api')->user();
    }
}
