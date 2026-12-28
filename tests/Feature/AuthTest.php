<?php

namespace Tests\Feature;

use App\Entities\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshDoctrineSchema;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDoctrineSchema;

    private function createUser(string $email = 'jane@example.com', string $password = 'secret-password', bool $verified = true): User
    {
        $user = new User('Jane', 'Doe', $email, Hash::make($password));

        if ($verified) {
            $user->markEmailAsVerified();
        }

        $this->em()->persist($user);
        $this->em()->flush();

        return $user;
    }

    private function verificationUrl(User $user, int $expiresInMinutes = 60, ?string $email = null): string
    {
        return URL::temporarySignedRoute('auth.verification.verify', now()->addMinutes($expiresInMinutes), [
            'id' => $user->getId(),
            'hash' => sha1($email ?? $user->getEmail()),
        ]);
    }

    private function reloadUser(User $user): User
    {
        $this->em()->clear();

        return $this->em()->find(User::class, $user->getId());
    }

    public function test_user_can_register_and_is_sent_a_verification_email_instead_of_a_token(): void
    {
        Notification::fake();

        $response = $this->postJson('/api/auth/register', [
            'first_name' => 'Jane',
            'last_name' => 'Doe',
            'email' => 'Jane@Example.com',
            'password' => 'secret-password',
            'password_confirmation' => 'secret-password',
        ]);

        $response->assertCreated()
            ->assertJsonStructure(['message', 'user' => ['id', 'first_name', 'last_name', 'email']])
            ->assertJsonPath('user.first_name', 'Jane')
            ->assertJsonPath('user.last_name', 'Doe')
            ->assertJsonMissingPath('access_token')
            ->assertJsonPath('user.email', 'jane@example.com')
            ->assertJsonPath('user.email_verified_at', null)
            ->assertJsonMissingPath('user.password');

        $this->assertTrue(Str::isUuid($response->json('user.id')));

        $user = $this->em()->getRepository(User::class)->findOneBy(['email' => 'jane@example.com']);
        $this->assertNotNull($user);

        Notification::assertSentTo($user, VerifyEmail::class, function (VerifyEmail $notification) use ($user): bool {
            $link = $notification->toMail($user)->actionUrl;

            return str_contains($link, '/api/auth/email/verify/'.$user->getId().'/');
        });
    }

    public function test_verification_link_verifies_the_email_and_redirects_to_sign_in(): void
    {
        $user = $this->createUser(verified: false);

        $this->get($this->verificationUrl($user))
            ->assertRedirect(config('app.frontend_url').'/sign-in?verification=success');

        $this->assertNotNull($this->reloadUser($user)->getEmailVerifiedAt());
    }

    public function test_verification_link_with_tampered_signature_is_rejected(): void
    {
        $user = $this->createUser(verified: false);

        $this->get($this->verificationUrl($user).'0')
            ->assertRedirect(config('app.frontend_url').'/sign-in?verification=invalid');

        $this->assertNull($this->reloadUser($user)->getEmailVerifiedAt());
    }

    public function test_verification_link_for_another_email_is_rejected(): void
    {
        $user = $this->createUser(verified: false);

        $this->get($this->verificationUrl($user, email: 'other@example.com'))
            ->assertRedirect(config('app.frontend_url').'/sign-in?verification=invalid');

        $this->assertNull($this->reloadUser($user)->getEmailVerifiedAt());
    }

    public function test_expired_verification_link_is_rejected(): void
    {
        $user = $this->createUser(verified: false);
        $url = $this->verificationUrl($user, expiresInMinutes: 60);

        $this->travel(61)->minutes();

        $this->get($url)->assertRedirect(config('app.frontend_url').'/sign-in?verification=expired');

        $this->assertNull($this->reloadUser($user)->getEmailVerifiedAt());
    }

    public function test_unverified_user_cannot_login(): void
    {
        $this->createUser(verified: false);

        $this->postJson('/api/auth/login', [
            'email' => 'jane@example.com',
            'password' => 'secret-password',
        ])->assertForbidden()
            ->assertJsonPath('error', 'email_not_verified')
            ->assertJsonMissingPath('access_token');
    }

    public function test_resend_sends_a_new_link_to_unverified_users_only(): void
    {
        Notification::fake();

        $unverified = $this->createUser('unverified@example.com', verified: false);
        $verified = $this->createUser('verified@example.com');

        foreach (['Unverified@Example.com', 'verified@example.com', 'nobody@example.com'] as $email) {
            $this->postJson('/api/auth/email/resend', ['email' => $email])->assertAccepted();
        }

        Notification::assertSentToTimes($unverified, VerifyEmail::class, 1);
        Notification::assertNotSentTo($verified, VerifyEmail::class);
    }

    public function test_register_rejects_duplicate_email(): void
    {
        $this->createUser();

        $this->postJson('/api/auth/register', [
            'first_name' => 'Jane',
            'last_name' => 'Doe',
            'email' => 'jane@example.com',
            'password' => 'secret-password',
            'password_confirmation' => 'secret-password',
        ])->assertUnprocessable()->assertJsonValidationErrors('email');
    }

    public function test_user_can_login_with_valid_credentials(): void
    {
        $this->createUser();

        $this->postJson('/api/auth/login', [
            'email' => 'jane@example.com',
            'password' => 'secret-password',
        ])->assertOk()->assertJsonStructure(['access_token', 'user']);
    }

    public function test_login_fails_with_wrong_password(): void
    {
        $this->createUser();

        $this->postJson('/api/auth/login', [
            'email' => 'jane@example.com',
            'password' => 'wrong',
        ])->assertUnauthorized();
    }

    public function test_me_requires_a_token(): void
    {
        $this->getJson('/api/auth/me')->assertUnauthorized();
    }

    public function test_me_returns_the_authenticated_user(): void
    {
        $user = $this->createUser();
        $token = auth('api')->login($user);

        $this->withToken($token)->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('user.id', $user->getId())
            ->assertJsonPath('user.email', 'jane@example.com');
    }

    public function test_refresh_issues_a_new_token(): void
    {
        $token = auth('api')->login($this->createUser());

        $newToken = $this->withToken($token)->postJson('/api/auth/refresh')
            ->assertOk()
            ->json('access_token');

        $this->assertNotSame($token, $newToken);
    }

    public function test_a_refreshed_token_is_accepted_only_during_the_grace_period(): void
    {
        $token = auth('api')->login($this->createUser());
        $this->withToken($token)->postJson('/api/auth/refresh')->assertOk();

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/auth/me')->assertOk();

        $this->travel(config('jwt.blacklist_grace_period') + 1)->seconds();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/auth/me')->assertUnauthorized();
    }

    public function test_logout_invalidates_the_token(): void
    {
        $token = auth('api')->login($this->createUser());

        $this->withToken($token)->postJson('/api/auth/logout')->assertNoContent();

        auth('api')->forgetUser();
        $this->app['auth']->forgetGuards();

        $this->withToken($token)->getJson('/api/auth/me')->assertUnauthorized();
    }

    public function test_logout_keeps_the_blacklist_in_its_own_cache_store_not_the_default_one(): void
    {
        config([
            'cache.stores.jwt-blacklist' => ['driver' => 'array'],
            'jwt.blacklist_cache_store' => 'jwt-blacklist',
        ]);
        $token = auth('api')->login($this->createUser());

        $this->withToken($token)->postJson('/api/auth/logout')->assertNoContent();

        Cache::store()->flush();
        auth('api')->forgetUser();
        $this->app['auth']->forgetGuards();

        $this->withToken($token)->getJson('/api/auth/me')->assertUnauthorized();
    }
}
