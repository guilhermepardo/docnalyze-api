<?php

declare(strict_types=1);

namespace App\Services\Folders;

use App\Entities\Activity;
use App\Entities\ActivityType;
use App\Entities\File;
use JsonSerializable;

/**
 * The most recent interaction with a file or folder: what happened, when, who did it, and which
 * file or folder it was about (for a folder, usually something inside it).
 */
final readonly class LastInteraction implements JsonSerializable
{
    /** The activities that count: sharing a file is only for Recent files. */
    public const array TYPES = [ActivityType::FileOpened, ActivityType::FileCommented, ActivityType::FileMoved, ActivityType::FolderMoved];

    public function __construct(public Activity $activity) {}

    /**
     * @return array{type: string, at: string, user: array{id: string, first_name: string, last_name: string}, item: array{type: string, id: string, name: string}}
     */
    public function jsonSerialize(): array
    {
        $type = $this->activity->getType();
        $user = $this->activity->getUser();
        $item = $this->activity->getItem();

        return [
            // Clients know opening a file as `file_accessed`.
            'type' => $type === ActivityType::FileOpened ? 'file_accessed' : $type->value,
            'at' => $this->activity->getOccurredAt()->format(DATE_ATOM),
            'user' => [
                'id' => $user->getId(),
                'first_name' => $user->getFirstName(),
                'last_name' => $user->getLastName(),
            ],
            'item' => [
                'type' => $item instanceof File ? 'file' : 'folder',
                'id' => $item->getId(),
                'name' => $item instanceof File ? $item->getOriginalFilename() : $item->getName(),
            ],
        ];
    }
}
