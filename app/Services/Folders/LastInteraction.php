<?php

declare(strict_types=1);

namespace App\Services\Folders;

use App\Entities\File;
use App\Entities\Folder;
use App\Entities\FolderAccessType;
use App\Entities\User;
use DateTimeImmutable;
use JsonSerializable;

/**
 * The most recent interaction with a file or folder: what happened, when, who did it, and which
 * file or folder it was about (for a folder, usually something inside it).
 */
final readonly class LastInteraction implements JsonSerializable
{
    public function __construct(
        public FolderAccessType $type,
        public DateTimeImmutable $at,
        public User $user,
        public File|Folder $item,
    ) {}

    /**
     * @return array{type: string, at: string, user: array{id: string, name: string}, item: array{type: string, id: string, name: string}}
     */
    public function jsonSerialize(): array
    {
        return [
            'type' => $this->type->value,
            'at' => $this->at->format(DATE_ATOM),
            'user' => [
                'id' => $this->user->getId(),
                'first_name' => $this->user->getFirstName(),
                'last_name' => $this->user->getLastName(),
            ],
            'item' => [
                'type' => $this->item instanceof File ? 'file' : 'folder',
                'id' => $this->item->getId(),
                'name' => $this->item instanceof File ? $this->item->getOriginalFilename() : $this->item->getName(),
            ],
        ];
    }
}
