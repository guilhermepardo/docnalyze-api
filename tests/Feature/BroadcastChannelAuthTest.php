<?php

namespace Tests\Feature;

use App\Entities\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshDoctrineSchema;
use Tests\TestCase;

class BroadcastChannelAuthTest extends TestCase
{
    use RefreshDoctrineSchema;

    protected function setUp(): void
    {
        parent::setUp();

        // The null broadcaster authorizes nothing; Reverb's checks the channel and signs locally, without the server.
        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'test-key',
            'broadcasting.connections.reverb.secret' => 'test-secret',
            'broadcasting.connections.reverb.app_id' => '1',
        ]);

        // Channels are registered on the broadcaster that was the default at boot, so register them on this one.
        require base_path('routes/channels.php');
    }

    private function createUser(string $email = 'jane@example.com'): User
    {
        $user = new User('Jane', 'Doe', $email, Hash::make('secret-password'));
        $this->em()->persist($user);
        $this->em()->flush();

        return $user;
    }

    public function test_user_can_subscribe_to_their_own_channel(): void
    {
        $user = $this->createUser();

        $this->withToken(auth('api')->login($user))
            ->postJson('/api/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => 'private-users.'.$user->getId()])
            ->assertOk()
            ->assertJsonStructure(['auth']);
    }

    public function test_user_cannot_subscribe_to_another_users_channel(): void
    {
        $user = $this->createUser();
        $other = $this->createUser('john@example.com');

        $this->withToken(auth('api')->login($user))
            ->postJson('/api/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => 'private-users.'.$other->getId()])
            ->assertForbidden();
    }

    public function test_channel_auth_requires_a_token(): void
    {
        $this->postJson('/api/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => 'private-users.'.Str::uuid7()])
            ->assertUnauthorized();
    }
}
