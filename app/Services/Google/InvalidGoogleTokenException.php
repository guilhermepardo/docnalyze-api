<?php

declare(strict_types=1);

namespace App\Services\Google;

use RuntimeException;

/**
 * Thrown when a Google ID token is malformed, forged, expired or issued for another client.
 */
class InvalidGoogleTokenException extends RuntimeException {}
