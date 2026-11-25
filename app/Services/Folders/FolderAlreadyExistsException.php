<?php

declare(strict_types=1);

namespace App\Services\Folders;

use RuntimeException;

/**
 * Thrown when creating or moving a folder to a path that is already taken in the user's folder tree.
 */
class FolderAlreadyExistsException extends RuntimeException {}
