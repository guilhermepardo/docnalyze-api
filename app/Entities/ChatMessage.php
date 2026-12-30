<?php

declare(strict_types=1);

namespace App\Entities;

use App\Entities\Concerns\HasUuid;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use JsonSerializable;

/**
 * What a user wrote in one of their {@see Conversation}s. IDs are UUIDv7, which sort by the time they were made.
 */
#[ORM\Entity]
#[ORM\Table(name: 'chat_messages')]
#[ORM\HasLifecycleCallbacks]
class ChatMessage implements JsonSerializable
{
    use HasUuid;

    #[ORM\ManyToOne(targetEntity: Conversation::class)]
    #[ORM\JoinColumn(name: 'conversation_id', nullable: false, onDelete: 'CASCADE')]
    private Conversation $conversation;

    #[ORM\Column(type: Types::TEXT)]
    private string $body;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $createdAt;

    public function __construct(Conversation $conversation, string $body)
    {
        $this->generateId();
        $this->conversation = $conversation;
        $this->body = $body;
    }

    #[ORM\PrePersist]
    public function onPrePersist(): void
    {
        $this->createdAt = new DateTimeImmutable;
    }

    /**
     * @return array{id: string, conversation_id: string, body: string, created_at: string}
     */
    public function jsonSerialize(): array
    {
        return [
            'id' => $this->id,
            'conversation_id' => $this->conversation->getId(),
            'body' => $this->body,
            'created_at' => $this->createdAt->format(DATE_ATOM),
        ];
    }
}
