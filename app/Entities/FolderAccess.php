<?php

declare(strict_types=1);

namespace App\Entities;

use App\Entities\Concerns\HasUuid;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use JsonSerializable;

/**
 * Activity inside a folder: a user opened a file in it, or moved a file or folder into it. One is
 * recorded for every folder on the path, so activity in "invoices/2026" also counts for "invoices".
 *
 * `file` is set for file activity and `movedFolder` for a moved folder. Deleting the folder, the
 * user, or the file or folder the activity is about removes it.
 */
#[ORM\Entity]
#[ORM\Table(name: 'folder_accesses')]
#[ORM\Index(name: 'folder_accesses_folder_accessed_at_index', columns: ['folder_id', 'accessed_at'])]
#[ORM\HasLifecycleCallbacks]
class FolderAccess implements JsonSerializable
{
    use HasUuid;

    #[ORM\ManyToOne(targetEntity: Folder::class)]
    #[ORM\JoinColumn(name: 'folder_id', nullable: false, onDelete: 'CASCADE')]
    private Folder $folder;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'user_id', nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\Column(type: Types::STRING, length: 32, enumType: FolderAccessType::class)]
    private FolderAccessType $type;

    #[ORM\ManyToOne(targetEntity: File::class)]
    #[ORM\JoinColumn(name: 'file_id', nullable: true, onDelete: 'CASCADE')]
    private ?File $file;

    #[ORM\ManyToOne(targetEntity: Folder::class)]
    #[ORM\JoinColumn(name: 'moved_folder_id', nullable: true, onDelete: 'CASCADE')]
    private ?Folder $movedFolder;

    #[ORM\Column(name: 'accessed_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $accessedAt;

    private function __construct(Folder $folder, User $user, FolderAccessType $type, ?File $file = null, ?Folder $movedFolder = null)
    {
        $this->generateId();
        $this->folder = $folder;
        $this->user = $user;
        $this->type = $type;
        $this->file = $file;
        $this->movedFolder = $movedFolder;
    }

    public static function fileAccessed(Folder $folder, User $user, File $file): self
    {
        return new self($folder, $user, FolderAccessType::FileAccessed, file: $file);
    }

    public static function fileMoved(Folder $folder, User $user, File $file): self
    {
        return new self($folder, $user, FolderAccessType::FileMoved, file: $file);
    }

    public static function folderMoved(Folder $folder, User $user, Folder $movedFolder): self
    {
        return new self($folder, $user, FolderAccessType::FolderMoved, movedFolder: $movedFolder);
    }

    #[ORM\PrePersist]
    public function onPrePersist(): void
    {
        $this->accessedAt = new DateTimeImmutable;
    }

    public function getFolder(): Folder
    {
        return $this->folder;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getType(): FolderAccessType
    {
        return $this->type;
    }

    public function getFile(): ?File
    {
        return $this->file;
    }

    public function getMovedFolder(): ?Folder
    {
        return $this->movedFolder;
    }

    public function getAccessedAt(): DateTimeImmutable
    {
        return $this->accessedAt;
    }

    /**
     * @return array{id: string, folder_id: string, type: string, file_id: ?string, moved_folder_id: ?string, user: array{id: string, name: string, email: string}, accessed_at: string}
     */
    public function jsonSerialize(): array
    {
        return [
            'id' => $this->id,
            'folder_id' => $this->folder->getId(),
            'type' => $this->type->value,
            'file_id' => $this->file?->getId(),
            'moved_folder_id' => $this->movedFolder?->getId(),
            'user' => [
                'id' => $this->user->getId(),
                'first_name' => $this->user->getFirstName(),
                'last_name' => $this->user->getLastName(),
                'email' => $this->user->getEmail(),
            ],
            'accessed_at' => $this->accessedAt->format(DATE_ATOM),
        ];
    }
}
