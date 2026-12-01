<?php

declare(strict_types=1);

namespace App\Entities;

use App\Entities\Concerns\HasUuid;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use JsonSerializable;

/**
 * Records an action a user took on a file: opening it (being handed a signed URL to view it, as its
 * owner or through a share), or, for its owner, sharing it with another user or removing that
 * user's access. These records are
 * what the Recent files list is built from. Deleting the file or a user removes their records.
 */
#[ORM\Entity]
#[ORM\Table(name: 'file_accesses')]
#[ORM\Index(name: 'file_accesses_file_accessed_at_index', columns: ['file_id', 'accessed_at'])]
#[ORM\HasLifecycleCallbacks]
class FileAccess implements JsonSerializable
{
    use HasUuid;

    #[ORM\ManyToOne(targetEntity: File::class)]
    #[ORM\JoinColumn(name: 'file_id', nullable: false, onDelete: 'CASCADE')]
    private File $file;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'user_id', nullable: false, onDelete: 'CASCADE')]
    private User $user;

    /** Existing rows predate sharing being recorded, so they all count as opened. */
    #[ORM\Column(type: Types::STRING, length: 32, enumType: FileAccessType::class, options: ['default' => 'opened'])]
    private FileAccessType $type;

    /** Who the file was shared with or whose access was removed; null when it was opened. */
    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'shared_with_id', nullable: true, onDelete: 'CASCADE')]
    private ?User $sharedWith;

    #[ORM\Column(name: 'ip_address', type: Types::STRING, length: 45, nullable: true)]
    private ?string $ipAddress;

    #[ORM\Column(name: 'user_agent', type: Types::STRING, length: 255, nullable: true)]
    private ?string $userAgent;

    #[ORM\Column(name: 'accessed_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $accessedAt;

    /**
     * The user opened the file. Use {@see self::shared()} / {@see self::unshared()} to record a share or its removal.
     */
    public function __construct(File $file, User $user, ?string $ipAddress = null, ?string $userAgent = null)
    {
        $this->generateId();
        $this->file = $file;
        $this->user = $user;
        $this->type = FileAccessType::Opened;
        $this->sharedWith = null;
        $this->ipAddress = $ipAddress;
        $this->userAgent = $userAgent === null ? null : mb_substr($userAgent, 0, 255);
    }

    /**
     * The file's owner shared it with `$recipient`. Call persist()/flush() to save.
     */
    public static function shared(File $file, User $owner, User $recipient, ?string $ipAddress = null, ?string $userAgent = null): self
    {
        return self::shareAction(FileAccessType::Shared, $file, $owner, $recipient, $ipAddress, $userAgent);
    }

    /**
     * The file's owner removed `$recipient`'s access to it. Call persist()/flush() to save.
     */
    public static function unshared(File $file, User $owner, User $recipient, ?string $ipAddress = null, ?string $userAgent = null): self
    {
        return self::shareAction(FileAccessType::Unshared, $file, $owner, $recipient, $ipAddress, $userAgent);
    }

    private static function shareAction(FileAccessType $type, File $file, User $owner, User $recipient, ?string $ipAddress, ?string $userAgent): self
    {
        $access = new self($file, $owner, $ipAddress, $userAgent);
        $access->type = $type;
        $access->sharedWith = $recipient;

        return $access;
    }

    #[ORM\PrePersist]
    public function onPrePersist(): void
    {
        $this->accessedAt = new DateTimeImmutable;
    }

    public function getFile(): File
    {
        return $this->file;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getType(): FileAccessType
    {
        return $this->type;
    }

    public function getSharedWith(): ?User
    {
        return $this->sharedWith;
    }

    public function getIpAddress(): ?string
    {
        return $this->ipAddress;
    }

    public function getUserAgent(): ?string
    {
        return $this->userAgent;
    }

    public function getAccessedAt(): DateTimeImmutable
    {
        return $this->accessedAt;
    }

    /**
     * @return array{id: string, file_id: string, type: string, user: array{id: string, first_name: string, last_name: string, email: string}, shared_with: array{id: string, first_name: string, last_name: string, email: string}|null, ip_address: ?string, user_agent: ?string, accessed_at: string}
     */
    public function jsonSerialize(): array
    {
        return [
            'id' => $this->id,
            'file_id' => $this->file->getId(),
            'type' => $this->type->value,
            'user' => [
                'id' => $this->user->getId(),
                'first_name' => $this->user->getFirstName(),
                'last_name' => $this->user->getLastName(),
                'email' => $this->user->getEmail(),
            ],
            'shared_with' => $this->sharedWith === null ? null : [
                'id' => $this->sharedWith->getId(),
                'first_name' => $this->sharedWith->getFirstName(),
                'last_name' => $this->sharedWith->getLastName(),
                'email' => $this->sharedWith->getEmail(),
            ],
            'ip_address' => $this->ipAddress,
            'user_agent' => $this->userAgent,
            'accessed_at' => $this->accessedAt->format(DATE_ATOM),
        ];
    }
}
