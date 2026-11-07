<?php

namespace Tests\Feature;

use App\Entities\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshDoctrineSchema;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDoctrineSchema;

    private function createUser(string $email = 'jane@example.com', string $password = 'secret-password'): User
    {
        $user = new User('Jane', $email, Hash::make($password));
        $this->em()->persist($user);
        $this->em()->flush();

        return $user;
    }

    public function test_user_can_register_and_receives_a_token(): void
    {
        $response = $this->postJson('/api/auth/register', [
            'name' => 'Jane',
            'email' => 'Jane@Example.com',
            'password' => 'secret-password',
            'password_confirmation' => 'secret-password',
        ]);

        $response->assertCreated()
            ->assertJsonStructure(['access_token', 'token_type', 'expires_in', 'user' => ['id', 'name', 'email']])
            ->assertJsonPath('user.email', 'jane@example.com')
            ->assertJsonMissingPath('user.password');

        $this->assertTrue(Str::isUuid($response->json('user.id')));

        $this->assertNotNull($this->em()->getRepository(User::class)->findOneBy(['email' => 'jane@example.com']));
    }

    public function test_register_rejects_duplicate_email(): void
    {
        $this->createUser();

        $this->postJson('/api/auth/register', [
            'name' => 'Jane',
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

    public function test_logout_invalidates_the_token(): void
    {
        $token = auth('api')->login($this->createUser());

        $this->withToken($token)->postJson('/api/auth/logout')->assertNoContent();

        auth('api')->forgetUser();
        $this->app['auth']->forgetGuards();

        $this->withToken($token)->getJson('/api/auth/me')->assertUnauthorized();
    }
}
