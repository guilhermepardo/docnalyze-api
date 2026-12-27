<?php

declare(strict_types=1);

namespace App\Entities;

/**
 * What an {@see Activity} records a user doing with a file or folder.
 */
enum ActivityType: string
{
    /** The user opened the file (was handed a signed URL to view it). */
    case FileOpened = 'file_opened';

    /** The user wrote a comment on the file, or a reply to one. */
    case FileCommented = 'file_commented';

    /** The owner shared the file with another user ({@see Activity::getTargetUser()}). */
    case FileShared = 'file_shared';

    /** The owner removed another user's access to the file ({@see Activity::getTargetUser()}). */
    case FileUnshared = 'file_unshared';

    /** The file was moved into another folder. */
    case FileMoved = 'file_moved';

    /** The folder was moved into another folder. */
    case FolderMoved = 'folder_moved';
}
