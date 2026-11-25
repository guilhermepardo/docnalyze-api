<?php

declare(strict_types=1);

namespace App\Services\Google;

/**
 * The claims we use from a verified Google ID token.
 */
final readonly class GoogleIdentity
{
    public function __construct(
        public string $googleId,
        public string $email,
        public bool $emailVerified,
        public ?string $givenName,
        public ?string $familyName,
        public ?string $name,
    ) {}

    /**
     * given_name is absent for some accounts; fall back to the full name, then the email's local part.
     */
    public function firstName(): string
    {
        $firstName = trim($this->givenName ?? $this->name ?? '');

        return $firstName !== '' ? $firstName : strstr($this->email, '@', true);
    }

    /**
     * family_name is optional on Google accounts.
     */
    public function lastName(): string
    {
        return trim($this->familyName ?? '');
    }
}
