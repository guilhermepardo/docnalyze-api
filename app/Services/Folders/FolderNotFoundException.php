<?php

declare(strict_types=1);

namespace App\Services\Folders;

use RuntimeException;

/**
 * Thrown when a folder path does not exist in the user's folder tree.
 */
class FolderNotFoundException extends RuntimeException {}
