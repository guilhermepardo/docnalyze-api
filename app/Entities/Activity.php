<?php

declare(strict_types=1);

namespace App\Entities;

use App\Entities\Concerns\HasUuid;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Something a user did with a file or folder: one row per action, whatever its type. It is about either a file or
 * a folder, never both. What happened inside a folder is not stored on it, but found through what the folder
 * contains (ActivityService). Deleting the file, the folder or a user involved
 * removes it.
 */
#[ORM\Entity]
#[ORM\Table(name: 'activities')]
#[ORM\Index(name: 'activities_file_occurred_at_index', columns: ['file_id', 'occurred_at'])]
#[ORM\Index(name: 'activities_folder_occurred_at_index', columns: ['folder_id', 'occurred_at'])]
#[ORM\HasLifecycleCallbacks]
class Activity
{
    use HasUuid;

    #[ORM\Column(type: Types::STRING, length: 32, enumType: ActivityType::class)]
    private ActivityType $type;

    /** Who did it. */
    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'user_id', nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\ManyToOne(targetEntity: File::class)]
    #[ORM\JoinColumn(name: 'file_id', nullable: true, onDelete: 'CASCADE')]
    private ?File $file;

    #[ORM\ManyToOne(targetEntity: Folder::class)]
    #[ORM\JoinColumn(name: 'folder_id', nullable: true, onDelete: 'CASCADE')]
    private ?Folder $folder;

    /** Who the file was shared with or whose access was removed; null for any other action. */
    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'target_user_id', nullable: true, onDelete: 'CASCADE')]
    private ?User $targetUser;

    #[ORM\Column(name: 'ip_address', type: Types::STRING, length: 45, nullable: true)]
    private ?string $ipAddress;

    #[ORM\Column(name: 'user_agent', type: Types::STRING, length: 255, nullable: true)]
    private ?string $userAgent;

    #[ORM\Column(name: 'occurred_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $occurredAt;

    public function __construct(ActivityType $type, User $user, File|Folder $item, ?User $targetUser = null, ?string $ipAddress = null, ?string $userAgent = null)
    {
        $this->generateId();
        $this->type = $type;
        $this->user = $user;
        $this->file = $item instanceof File ? $item : null;
        $this->folder = $item instanceof Folder ? $item : null;
        $this->targetUser = $targetUser;
        $this->ipAddress = $ipAddress;
        $this->userAgent = $userAgent === null ? null : mb_substr($userAgent, 0, 255);
    }

    #[ORM\PrePersist]
    public function onPrePersist(): void
    {
        $this->occurredAt = new DateTimeImmutable;
    }

    public function getType(): ActivityType
    {
        return $this->type;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    /** The file or folder it is about. */
    public function getItem(): File|Folder
    {
        /** @var File|Folder */
        return $this->file ?? $this->folder;
    }

    public function getTargetUser(): ?User
    {
        return $this->targetUser;
    }

    public function getIpAddress(): ?string
    {
        return $this->ipAddress;
    }

    public function getUserAgent(): ?string
    {
        return $this->userAgent;
    }

    public function getOccurredAt(): DateTimeImmutable
    {
        return $this->occurredAt;
    }
}
