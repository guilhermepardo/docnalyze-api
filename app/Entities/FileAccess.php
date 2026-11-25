<?php

declare(strict_types=1);

namespace App\Entities;

use App\Entities\Concerns\HasUuid;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use JsonSerializable;

/**
 * Records that a user accessed a file, i.e. was handed a signed URL to view it, either as its owner
 * or through a share. Deleting the file or the user removes their access records.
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

    #[ORM\Column(name: 'ip_address', type: Types::STRING, length: 45, nullable: true)]
    private ?string $ipAddress;

    #[ORM\Column(name: 'user_agent', type: Types::STRING, length: 255, nullable: true)]
    private ?string $userAgent;

    #[ORM\Column(name: 'accessed_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $accessedAt;

    public function __construct(File $file, User $user, ?string $ipAddress = null, ?string $userAgent = null)
    {
        $this->generateId();
        $this->file = $file;
        $this->user = $user;
        $this->ipAddress = $ipAddress;
        $this->userAgent = $userAgent === null ? null : mb_substr($userAgent, 0, 255);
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
     * @return array{id: string, file_id: string, user: array{id: string, name: string, email: string}, ip_address: ?string, user_agent: ?string, accessed_at: string}
     */
    public function jsonSerialize(): array
    {
        return [
            'id' => $this->id,
            'file_id' => $this->file->getId(),
            'user' => [
                'id' => $this->user->getId(),
                'first_name' => $this->user->getFirstName(),
                'last_name' => $this->user->getLastName(),
                'email' => $this->user->getEmail(),
            ],
            'ip_address' => $this->ipAddress,
            'user_agent' => $this->userAgent,
            'accessed_at' => $this->accessedAt->format(DATE_ATOM),
        ];
    }
}
