<?php

namespace Tests\Feature;

use App\Entities\User;
use App\Services\Google\GoogleIdTokenVerifier;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use OpenSSLAsymmetricKey;
use Tests\Concerns\RefreshDoctrineSchema;
use Tests\TestCase;

class GoogleSignInTest extends TestCase
{
    use RefreshDoctrineSchema;

    private const string CLIENT_ID = 'test-client-id.apps.googleusercontent.com';

    private const string KID = 'test-key';

    private OpenSSLAsymmetricKey $googleKey;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.google.client_id' => self::CLIENT_ID]);

        // Stands in for Google's signing key; its public half is served as Google's JWKS.
        $this->googleKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $rsa = openssl_pkey_get_details($this->googleKey)['rsa'];

        Http::fake([
            GoogleIdTokenVerifier::CERTS_URL => Http::response([
                'keys' => [[
                    'kty' => 'RSA',
                    'alg' => 'RS256',
                    'use' => 'sig',
                    'kid' => self::KID,
                    'n' => $this->base64Url($rsa['n']),
                    'e' => $this->base64Url($rsa['e']),
                ]],
            ], headers: ['Cache-Control' => 'public, max-age=3600']),
        ]);
    }

    private function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function idToken(array $overrides = [], ?OpenSSLAsymmetricKey $key = null): string
    {
        $claims = array_merge([
            'iss' => 'https://accounts.google.com',
            'aud' => self::CLIENT_ID,
            'sub' => '110169484474386276334',
            'email' => 'Jane@Example.com',
            'email_verified' => true,
            'given_name' => 'Jane',
            'family_name' => 'Doe',
            'name' => 'Jane Doe',
            'iat' => time(),
            'exp' => time() + 3600,
        ], $overrides);

        return JWT::encode($claims, $key ?? $this->googleKey, 'RS256', self::KID);
    }

    private function createPasswordUser(bool $verified): User
    {
        $user = new User('Jane', 'Doe', 'jane@example.com', Hash::make('secret-password'));

        if ($verified) {
            $user->markEmailAsVerified();
        }

        $this->em()->persist($user);
        $this->em()->flush();

        return $user;
    }

    private function reloadUser(string $email = 'jane@example.com'): ?User
    {
        $this->em()->clear();

        return $this->em()->getRepository(User::class)->findOneBy(['email' => $email]);
    }

    private function passwordLogin(): TestResponse
    {
        return $this->postJson('/api/auth/login', ['email' => 'jane@example.com', 'password' => 'secret-password']);
    }

    public function test_first_google_sign_in_creates_a_verified_passwordless_account(): void
    {
        Notification::fake();

        $response = $this->postJson('/api/auth/google', ['id_token' => $this->idToken()]);

        $response->assertCreated()
            ->assertJsonStructure(['access_token', 'token_type', 'expires_in', 'user' => ['id', 'first_name', 'last_name', 'email']])
            ->assertJsonPath('user.first_name', 'Jane')
            ->assertJsonPath('user.last_name', 'Doe')
            ->assertJsonPath('user.email', 'jane@example.com')
            ->assertJsonMissingPath('user.password')
            ->assertJsonMissingPath('user.google_id');

        $this->assertNotNull($response->json('user.email_verified_at'));

        $user = $this->reloadUser();
        $this->assertSame('110169484474386276334', $user->getGoogleId());
        $this->assertFalse($user->hasPassword());

        Notification::assertNothingSent();

        $this->getJson('/api/auth/me', ['Authorization' => 'Bearer '.$response->json('access_token')])
            ->assertOk()
            ->assertJsonPath('user.email', 'jane@example.com');
    }

    public function test_returning_google_user_signs_in_to_the_same_account(): void
    {
        $first = $this->postJson('/api/auth/google', ['id_token' => $this->idToken()])->assertCreated();

        // Google lets users change their email; the account is matched by "sub", not by email.
        $second = $this->postJson('/api/auth/google', ['id_token' => $this->idToken(['email' => 'jane.new@example.com'])]);

        $second->assertOk()
            ->assertJsonStructure(['access_token'])
            ->assertJsonPath('user.id', $first->json('user.id'))
            ->assertJsonPath('user.email', 'jane@example.com');

        $this->assertCount(1, $this->em()->getRepository(User::class)->findAll());
    }

    public function test_name_falls_back_when_google_omits_given_and_family_name(): void
    {
        $this->postJson('/api/auth/google', ['id_token' => $this->idToken(['given_name' => null, 'family_name' => null, 'name' => null])])
            ->assertCreated()
            ->assertJsonPath('user.first_name', 'jane')
            ->assertJsonPath('user.last_name', '');
    }

    public function test_google_sign_in_links_an_existing_verified_password_account(): void
    {
        $existing = $this->createPasswordUser(verified: true);

        $this->postJson('/api/auth/google', ['id_token' => $this->idToken()])
            ->assertOk()
            ->assertJsonPath('user.id', $existing->getId());

        $user = $this->reloadUser();
        $this->assertSame('110169484474386276334', $user->getGoogleId());
        $this->assertTrue($user->hasPassword());

        // Both sign-in methods keep working.
        $this->passwordLogin()->assertOk()->assertJsonStructure(['access_token']);
    }

    public function test_google_sign_in_takes_over_an_unverified_account_and_drops_its_password(): void
    {
        $this->createPasswordUser(verified: false);

        $this->postJson('/api/auth/google', ['id_token' => $this->idToken()])->assertOk();

        $user = $this->reloadUser();
        $this->assertTrue($user->hasVerifiedEmail());
        $this->assertFalse($user->hasPassword());

        // The password was set by someone who never proved they own the email.
        $this->passwordLogin()->assertUnauthorized();
    }

    public function test_google_only_account_cannot_sign_in_with_a_password(): void
    {
        $this->postJson('/api/auth/google', ['id_token' => $this->idToken()])->assertCreated();

        $this->passwordLogin()
            ->assertUnauthorized()
            ->assertJsonPath('message', 'Invalid credentials.');
    }

    public function test_email_linked_to_another_google_account_is_rejected(): void
    {
        $this->postJson('/api/auth/google', ['id_token' => $this->idToken()])->assertCreated();

        $this->postJson('/api/auth/google', ['id_token' => $this->idToken(['sub' => 'another-google-account'])])
            ->assertConflict()
            ->assertJsonPath('error', 'google_account_mismatch')
            ->assertJsonMissingPath('access_token');
    }

    public function test_unverified_google_email_is_rejected(): void
    {
        $this->createPasswordUser(verified: true);

        $this->postJson('/api/auth/google', ['id_token' => $this->idToken(['email_verified' => false])])
            ->assertForbidden()
            ->assertJsonPath('error', 'google_email_not_verified');

        $this->assertNull($this->reloadUser()->getGoogleId());
    }

    public function test_token_signed_by_another_key_is_rejected(): void
    {
        $forger = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);

        $this->postJson('/api/auth/google', ['id_token' => $this->idToken(key: $forger)])
            ->assertUnauthorized()
            ->assertJsonMissingPath('access_token');
    }

    public function test_token_for_another_client_is_rejected(): void
    {
        $this->postJson('/api/auth/google', ['id_token' => $this->idToken(['aud' => 'someone-else.apps.googleusercontent.com'])])
            ->assertUnauthorized();
    }

    public function test_token_from_another_issuer_is_rejected(): void
    {
        $this->postJson('/api/auth/google', ['id_token' => $this->idToken(['iss' => 'https://evil.example.com'])])
            ->assertUnauthorized();
    }

    public function test_expired_token_is_rejected(): void
    {
        $this->postJson('/api/auth/google', ['id_token' => $this->idToken(['iat' => time() - 7200, 'exp' => time() - 3600])])
            ->assertUnauthorized();
    }

    public function test_malformed_token_is_rejected(): void
    {
        $this->postJson('/api/auth/google', ['id_token' => 'not-a-jwt'])->assertUnauthorized();
    }

    public function test_id_token_is_required(): void
    {
        $this->postJson('/api/auth/google', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('id_token');
    }

    public function test_password_registration_rejects_an_email_owned_by_a_google_account(): void
    {
        $this->postJson('/api/auth/google', ['id_token' => $this->idToken()])->assertCreated();

        $this->postJson('/api/auth/register', [
            'first_name' => 'Jane',
            'last_name' => 'Doe',
            'email' => 'jane@example.com',
            'password' => 'secret-password',
            'password_confirmation' => 'secret-password',
        ])->assertUnprocessable()->assertJsonValidationErrors('email');
    }

    public function test_google_certs_are_cached(): void
    {
        $this->postJson('/api/auth/google', ['id_token' => $this->idToken()])->assertCreated();
        $this->postJson('/api/auth/google', ['id_token' => $this->idToken()])->assertOk();

        Http::assertSentCount(1);
    }
}
