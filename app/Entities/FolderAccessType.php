<?php

declare(strict_types=1);

namespace App\Entities;

/**
 * What a {@see FolderAccess} records happening inside a folder.
 */
enum FolderAccessType: string
{
    /** A file in the folder or one of its subfolders was opened. */
    case FileAccessed = 'file_accessed';

    /** A file was moved into the folder or one of its subfolders. */
    case FileMoved = 'file_moved';

    /** A folder was moved into the folder or one of its subfolders. */
    case FolderMoved = 'folder_moved';
}
