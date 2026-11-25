<?php

declare(strict_types=1);

namespace App\Entities;

use App\Entities\Concerns\HasUuid;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use JsonSerializable;

/**
 * Grants another user access to one of the owner's files: they can get a signed URL to view it.
 * Deleting the file or either user removes the share.
 */
#[ORM\Entity]
#[ORM\Table(name: 'file_shares')]
#[ORM\UniqueConstraint(name: 'file_shares_file_user_unique', columns: ['file_id', 'user_id'])]
#[ORM\HasLifecycleCallbacks]
class FileShare implements JsonSerializable
{
    use HasUuid;

    #[ORM\ManyToOne(targetEntity: File::class)]
    #[ORM\JoinColumn(name: 'file_id', nullable: false, onDelete: 'CASCADE')]
    private File $file;

    /** The user the file is shared with (never the file's owner). */
    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'user_id', nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $createdAt;

    public function __construct(File $file, User $user)
    {
        $this->generateId();
        $this->file = $file;
        $this->user = $user;
    }

    #[ORM\PrePersist]
    public function onPrePersist(): void
    {
        $this->createdAt = new DateTimeImmutable;
    }

    public function getFile(): File
    {
        return $this->file;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    /**
     * @return array{id: string, file_id: string, user: array{id: string, name: string, email: string}, created_at: string}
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
            'created_at' => $this->createdAt->format(DATE_ATOM),
        ];
    }
}
