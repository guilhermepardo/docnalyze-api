<?php

declare(strict_types=1);

namespace App\Services\Cloudinary;

use RuntimeException;

/**
 * Thrown when deleting a Cloudinary folder that still has subfolders or files.
 */
class FolderNotEmptyException extends RuntimeException {}
