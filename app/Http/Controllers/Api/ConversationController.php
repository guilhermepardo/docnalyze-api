<?php

namespace App\Http\Controllers\Api;

use App\Entities\User;
use App\Http\Controllers\Controller;
use App\Http\Requests\Chat\SendMessageRequest;
use App\Services\Chat\ChatService;
use Illuminate\Http\JsonResponse;

/**
 * The signed-in user's own chats; another user's are answered like ones that do not exist.
 */
class ConversationController extends Controller
{
    public function __construct(private readonly ChatService $chat) {}

    public function index(): JsonResponse
    {
        return response()->json(['conversations' => $this->chat->conversationsOf($this->user())]);
    }

    /**
     * A conversation with all its messages, oldest first.
     */
    public function show(string $conversationId): JsonResponse
    {
        $conversation = $this->chat->find($this->user(), $conversationId);

        if ($conversation === null) {
            return $this->notFound();
        }

        return response()->json(['conversation' => $conversation, 'messages' => $this->chat->messagesIn($conversation)]);
    }

    /**
     * Start a conversation with its first message.
     */
    public function store(SendMessageRequest $request): JsonResponse
    {
        return response()->json($this->chat->start($this->user(), $request->body()), 201);
    }

    public function sendMessage(SendMessageRequest $request, string $conversationId): JsonResponse
    {
        $conversation = $this->chat->find($this->user(), $conversationId);

        if ($conversation === null) {
            return $this->notFound();
        }

        return response()->json(['message' => $this->chat->send($conversation, $request->body())], 201);
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['message' => 'Conversation not found.'], 404);
    }

    private function user(): User
    {
        /** @var User */
        return auth('api')->user();
    }
}
