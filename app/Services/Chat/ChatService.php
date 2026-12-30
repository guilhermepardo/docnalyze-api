<?php

declare(strict_types=1);

namespace App\Services\Chat;

use App\Entities\ChatMessage;
use App\Entities\Conversation;
use App\Entities\User;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Users' conversations and the messages in them. Messages are only stored: nothing answers them yet.
 */
class ChatService
{
    public function __construct(private readonly EntityManagerInterface $em) {}

    /**
     * The user's conversations, last written in first.
     *
     * @return list<Conversation>
     */
    public function conversationsOf(User $user): array
    {
        return array_values($this->em->getRepository(Conversation::class)->findBy(['user' => $user], ['lastMessageAt' => 'DESC', 'id' => 'DESC']));
    }

    /**
     * Null when the user has no such conversation.
     */
    public function find(User $user, string $conversationId): ?Conversation
    {
        return $this->em->getRepository(Conversation::class)->findOneBy(['id' => $conversationId, 'user' => $user]);
    }

    /**
     * Oldest first.
     *
     * @return list<ChatMessage>
     */
    public function messagesIn(Conversation $conversation): array
    {
        return array_values($this->em->getRepository(ChatMessage::class)->findBy(['conversation' => $conversation], ['id' => 'ASC']));
    }

    /**
     * Start a conversation with its first message.
     *
     * @return array{conversation: Conversation, message: ChatMessage}
     */
    public function start(User $user, string $body): array
    {
        $conversation = new Conversation($user, $body);
        $this->em->persist($conversation);

        return ['conversation' => $conversation, 'message' => $this->send($conversation, $body)];
    }

    public function send(Conversation $conversation, string $body): ChatMessage
    {
        $message = new ChatMessage($conversation, $body);
        $conversation->touch();
        $this->em->persist($message);
        $this->em->flush();

        return $message;
    }
}
