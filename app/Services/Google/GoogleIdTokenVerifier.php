<?php

declare(strict_types=1);

namespace App\Services\Google;

use DomainException;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;
use UnexpectedValueException;

/**
 * Verifies the ID token ("credential") that Google Identity Services hands the frontend,
 * following https://developers.google.com/identity/gsi/web/guides/verify-google-id-token.
 */
class GoogleIdTokenVerifier
{
    public const string CERTS_URL = 'https://www.googleapis.com/oauth2/v3/certs';

    private const string CACHE_KEY = 'google.oauth2.certs';

    private const array ISSUERS = ['accounts.google.com', 'https://accounts.google.com'];

    /**
     * Seconds of clock skew tolerated on exp / iat / nbf.
     */
    private const int LEEWAY = 30;

    public function __construct(private readonly ?string $clientId) {}

    /**
     * @throws InvalidGoogleTokenException when the token is malformed, forged, expired or meant for another app.
     */
    public function verify(string $idToken): GoogleIdentity
    {
        if ($this->clientId === null || $this->clientId === '') {
            throw new RuntimeException('GOOGLE_CLIENT_ID is not configured.');
        }

        JWT::$leeway = self::LEEWAY;

        try {
            $claims = (array) JWT::decode($idToken, JWK::parseKeySet($this->certs(), 'RS256'));
        } catch (UnexpectedValueException|DomainException|InvalidArgumentException $e) {
            throw new InvalidGoogleTokenException('The Google ID token could not be verified: '.$e->getMessage(), previous: $e);
        }

        if (! in_array($claims['iss'] ?? null, self::ISSUERS, true)) {
            throw new InvalidGoogleTokenException('The Google ID token has an unexpected issuer.');
        }

        // aud is a single string for ID tokens issued to one client.
        if (($claims['aud'] ?? null) !== $this->clientId) {
            throw new InvalidGoogleTokenException('The Google ID token was issued for another application.');
        }

        if (! is_string($claims['sub'] ?? null) || $claims['sub'] === '' || ! is_string($claims['email'] ?? null) || $claims['email'] === '') {
            throw new InvalidGoogleTokenException('The Google ID token is missing the account id or email.');
        }

        return new GoogleIdentity(
            googleId: $claims['sub'],
            email: mb_strtolower($claims['email']),
            emailVerified: ($claims['email_verified'] ?? false) === true,
            givenName: is_string($claims['given_name'] ?? null) ? $claims['given_name'] : null,
            familyName: is_string($claims['family_name'] ?? null) ? $claims['family_name'] : null,
            name: is_string($claims['name'] ?? null) ? $claims['name'] : null,
        );
    }

    /**
     * Google's public signing keys (JWKS). Cached for the response's Cache-Control max-age,
     * which Google sets so that rotated keys are picked up in time.
     *
     * @return array{keys: list<array<string, string>>}
     */
    private function certs(): array
    {
        $cached = Cache::get(self::CACHE_KEY);

        if (is_array($cached)) {
            return $cached;
        }

        $response = Http::timeout(10)->acceptJson()->get(self::CERTS_URL)->throw();
        $certs = $response->json();

        if (! is_array($certs) || ! isset($certs['keys']) || ! is_array($certs['keys'])) {
            throw new RuntimeException('Google returned an unexpected certificate response.');
        }

        preg_match('/max-age=(\d+)/', $response->header('Cache-Control'), $matches);
        Cache::put(self::CACHE_KEY, $certs, (int) ($matches[1] ?? 3600));

        return $certs;
    }
}
