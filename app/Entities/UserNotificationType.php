<?php

declare(strict_types=1);

namespace App\Entities;

/**
 * What a {@see UserNotification} tells a user about.
 */
enum UserNotificationType: string
{
    /** The file's owner shared it with them. */
    case FileShared = 'file_shared';

    /** Someone wrote a comment, or a reply to one, on a file they can open ({@see UserNotification::getComment()}). */
    case FileCommented = 'file_commented';
}
