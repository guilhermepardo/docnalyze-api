<?php

declare(strict_types=1);

namespace App\Entities;

use App\Entities\Concerns\HasUuid;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use JsonSerializable;

/**
 * What a user wrote about a file: a main comment (no parent), or a reply to one. Replies go one level deep.
 * Either may have a {@see FileAnnotation}, showing the part of the file it is about.
 */
#[ORM\Entity]
#[ORM\Table(name: 'file_comments')]
#[ORM\HasLifecycleCallbacks]
class FileComment implements JsonSerializable
{
    use HasUuid;

    #[ORM\ManyToOne(targetEntity: File::class)]
    #[ORM\JoinColumn(name: 'file_id', nullable: false, onDelete: 'CASCADE')]
    private File $file;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'author_id', nullable: false, onDelete: 'CASCADE')]
    private User $author;

    /** The main comment this one replies to; null for the main comment. */
    #[ORM\ManyToOne(targetEntity: self::class)]
    #[ORM\JoinColumn(name: 'parent_id', nullable: true, onDelete: 'CASCADE')]
    private ?self $parent;

    #[ORM\Column(type: Types::TEXT)]
    private string $body;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'edited_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeImmutable $editedAt = null;

    public function __construct(File $file, User $author, string $body, ?self $parent = null)
    {
        $this->generateId();
        $this->file = $file;
        $this->author = $author;
        $this->body = $body;
        $this->parent = $parent;
    }

    #[ORM\PrePersist]
    public function onPrePersist(): void
    {
        $this->createdAt = new DateTimeImmutable;
    }

    public function edit(string $body): void
    {
        if ($body === $this->body) {
            return;
        }

        $this->body = $body;
        $this->editedAt = new DateTimeImmutable;
    }

    public function getFile(): File
    {
        return $this->file;
    }

    public function getAuthor(): User
    {
        return $this->author;
    }

    public function getBody(): string
    {
        return $this->body;
    }

    public function getParent(): ?self
    {
        return $this->parent;
    }

    /**
     * @return array{id: string, file_id: string, parent_id: ?string, author: array{id: string, first_name: string, last_name: string}, body: string, created_at: string, edited_at: ?string}
     */
    public function jsonSerialize(): array
    {
        return [
            'id' => $this->id,
            'file_id' => $this->file->getId(),
            'parent_id' => $this->parent?->getId(),
            'author' => [
                'id' => $this->author->getId(),
                'first_name' => $this->author->getFirstName(),
                'last_name' => $this->author->getLastName(),
            ],
            'body' => $this->body,
            'created_at' => $this->createdAt->format(DATE_ATOM),
            'edited_at' => $this->editedAt?->format(DATE_ATOM),
        ];
    }
}
