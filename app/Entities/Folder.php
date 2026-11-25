<?php

declare(strict_types=1);

namespace App\Entities;

use App\Entities\Concerns\HasUuid;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use JsonSerializable;

/**
 * A folder in a user's folder tree, mirrored to Cloudinary under the user's root folder.
 *
 * The tree is stored both as an adjacency list (`parent`, null for top-level folders) and as a
 * materialized `path` relative to the user's root folder (e.g. "invoices/2026"), so children,
 * lookups by path and whole subtrees can each be fetched with one indexed query.
 */
#[ORM\Entity]
#[ORM\Table(name: 'folders')]
#[ORM\UniqueConstraint(name: 'folders_user_path_unique', columns: ['user_id', 'path'])]
#[ORM\HasLifecycleCallbacks]
class Folder implements JsonSerializable
{
    use HasUuid;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'user_id', nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\ManyToOne(targetEntity: self::class)]
    #[ORM\JoinColumn(name: 'parent_id', nullable: true, onDelete: 'CASCADE')]
    private ?Folder $parent;

    #[ORM\Column(type: Types::STRING, length: 255)]
    private string $name;

    #[ORM\Column(type: Types::STRING, length: 255)]
    private string $path;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $updatedAt;

    public function __construct(User $user, ?Folder $parent, string $name)
    {
        $this->generateId();
        $this->user = $user;
        $this->moveTo($parent, $name);
    }

    #[ORM\PrePersist]
    public function onPrePersist(): void
    {
        $this->createdAt = new DateTimeImmutable;
        $this->updatedAt = $this->createdAt;
    }

    #[ORM\PreUpdate]
    public function onPreUpdate(): void
    {
        $this->updatedAt = new DateTimeImmutable;
    }

    /**
     * Rename the folder and/or move it under another parent (null for the user's root folder).
     * Descendants must be updated with {@see rebasePath()}.
     */
    public function moveTo(?Folder $parent, string $name): void
    {
        $this->parent = $parent;
        $this->name = $name;
        $this->path = $parent === null ? $name : $parent->getPath().'/'.$name;
    }

    /**
     * Replace the `$oldAncestorPath` prefix of this folder's path after an ancestor was moved to `$newAncestorPath`.
     */
    public function rebasePath(string $oldAncestorPath, string $newAncestorPath): void
    {
        $this->path = $newAncestorPath.substr($this->path, strlen($oldAncestorPath));
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getParent(): ?Folder
    {
        return $this->parent;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getPath(): string
    {
        return $this->path;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /**
     * @return array{id: string, parent_id: ?string, name: string, path: string, created_at: string, updated_at: string}
     */
    public function jsonSerialize(): array
    {
        return [
            'id' => $this->id,
            'parent_id' => $this->parent?->getId(),
            'name' => $this->name,
            'path' => $this->path,
            'created_at' => $this->createdAt->format(DATE_ATOM),
            'updated_at' => $this->updatedAt->format(DATE_ATOM),
        ];
    }
}
