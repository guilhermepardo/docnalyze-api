<?php

declare(strict_types=1);

namespace App\Entities;

/**
 * What a {@see FileAccess} records a user doing with a file.
 */
enum FileAccessType: string
{
    /** The user opened the file (was handed a signed URL to view it). */
    case Opened = 'opened';

    /** The owner shared the file with another user ({@see FileAccess::getSharedWith()}). */
    case Shared = 'shared';

    /** The owner removed another user's access to the file ({@see FileAccess::getSharedWith()}). */
    case Unshared = 'unshared';
}
