<?php

declare(strict_types=1);

namespace App\Entities;

use App\Entities\Concerns\HasUuid;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use JsonSerializable;

/**
 * Tells one user about something another did with a file they can open: one row per recipient, unlike an
 * {@see Activity}. Deleting the file, the comment or either user removes it, and so does ending the recipient's
 * access to the file (NotificationService).
 */
#[ORM\Entity]
#[ORM\Table(name: 'user_notifications')]
#[ORM\Index(name: 'user_notifications_recipient_created_at_index', columns: ['recipient_id', 'created_at'])]
#[ORM\HasLifecycleCallbacks]
class UserNotification implements JsonSerializable
{
    use HasUuid;

    /** How much of a comment is sent with its notification, in characters. */
    private const int EXCERPT_LENGTH = 140;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'recipient_id', nullable: false, onDelete: 'CASCADE')]
    private User $recipient;

    /** Who shared the file or wrote the comment. */
    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'actor_id', nullable: false, onDelete: 'CASCADE')]
    private User $actor;

    #[ORM\Column(type: Types::STRING, length: 32, enumType: UserNotificationType::class)]
    private UserNotificationType $type;

    #[ORM\ManyToOne(targetEntity: File::class)]
    #[ORM\JoinColumn(name: 'file_id', nullable: false, onDelete: 'CASCADE')]
    private File $file;

    /** The comment or reply written; null when the file was shared. */
    #[ORM\ManyToOne(targetEntity: FileComment::class)]
    #[ORM\JoinColumn(name: 'comment_id', nullable: true, onDelete: 'CASCADE')]
    private ?FileComment $comment;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'read_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeImmutable $readAt = null;

    public function __construct(User $recipient, User $actor, UserNotificationType $type, File $file, ?FileComment $comment = null)
    {
        $this->generateId();
        $this->recipient = $recipient;
        $this->actor = $actor;
        $this->type = $type;
        $this->file = $file;
        $this->comment = $comment;
    }

    #[ORM\PrePersist]
    public function onPrePersist(): void
    {
        $this->createdAt = new DateTimeImmutable;
    }

    public function markAsRead(): void
    {
        $this->readAt ??= new DateTimeImmutable;
    }

    public function getRecipient(): User
    {
        return $this->recipient;
    }

    public function getComment(): ?FileComment
    {
        return $this->comment;
    }

    /**
     * @return array{id: string, type: string, actor: array{id: string, first_name: string, last_name: string}, file: array{id: string, original_filename: string}, comment: ?array{id: string, parent_id: ?string, excerpt: string}, created_at: string, read_at: ?string}
     */
    public function jsonSerialize(): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type->value,
            'actor' => [
                'id' => $this->actor->getId(),
                'first_name' => $this->actor->getFirstName(),
                'last_name' => $this->actor->getLastName(),
            ],
            'file' => [
                'id' => $this->file->getId(),
                'original_filename' => $this->file->getOriginalFilename(),
            ],
            'comment' => $this->comment === null ? null : [
                'id' => $this->comment->getId(),
                'parent_id' => $this->comment->getParent()?->getId(),
                'excerpt' => mb_strimwidth($this->comment->getBody(), 0, self::EXCERPT_LENGTH, '…'),
            ],
            'created_at' => $this->createdAt->format(DATE_ATOM),
            'read_at' => $this->readAt?->format(DATE_ATOM),
        ];
    }
}
