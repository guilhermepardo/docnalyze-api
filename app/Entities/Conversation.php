<?php

declare(strict_types=1);

namespace App\Entities;

use App\Entities\Concerns\HasUuid;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Illuminate\Support\Str;
use JsonSerializable;

/**
 * One of a user's chats, which only they can open. It holds {@see ChatMessage}s, and starts with the first of them.
 */
#[ORM\Entity]
#[ORM\Table(name: 'conversations')]
#[ORM\Index(name: 'conversations_user_last_message_at_index', columns: ['user_id', 'last_message_at'])]
#[ORM\HasLifecycleCallbacks]
class Conversation implements JsonSerializable
{
    use HasUuid;

    private const int TITLE_LENGTH = 80;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'user_id', nullable: false, onDelete: 'CASCADE')]
    private User $user;

    /** The beginning of the first message, on one line. */
    #[ORM\Column(type: Types::STRING, length: self::TITLE_LENGTH)]
    private string $title;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'last_message_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $lastMessageAt;

    public function __construct(User $user, string $firstMessage)
    {
        $this->generateId();
        $this->user = $user;
        $this->title = mb_strimwidth(Str::squish($firstMessage), 0, self::TITLE_LENGTH, '…');
        $this->touch();
    }

    #[ORM\PrePersist]
    public function onPrePersist(): void
    {
        $this->createdAt = new DateTimeImmutable;
    }

    /**
     * Record that a message was just added.
     */
    public function touch(): void
    {
        $this->lastMessageAt = new DateTimeImmutable;
    }

    /**
     * @return array{id: string, title: string, created_at: string, last_message_at: string}
     */
    public function jsonSerialize(): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'created_at' => $this->createdAt->format(DATE_ATOM),
            'last_message_at' => $this->lastMessageAt->format(DATE_ATOM),
        ];
    }
}
