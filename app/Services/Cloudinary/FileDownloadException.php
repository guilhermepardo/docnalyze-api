<?php

declare(strict_types=1);

namespace App\Services\Cloudinary;

use RuntimeException;

/**
 * Thrown when a file cannot be downloaded from Cloudinary.
 */
class FileDownloadException extends RuntimeException {}
