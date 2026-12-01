<?php

namespace Tests\Feature;

use App\Entities\File;
use App\Entities\FileShare;
use App\Entities\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshDoctrineSchema;
use Tests\TestCase;

class UserLookupTest extends TestCase
{
    use RefreshDoctrineSchema;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.cloudinary.url' => 'cloudinary://test-key:test-secret@test-cloud',
            'services.cloudinary.folder' => 'docnalyze',
        ]);
    }

    private function createUser(string $email, string $firstName = 'Jane', string $lastName = 'Doe'): User
    {
        $user = new User($firstName, $lastName, $email, Hash::make('secret-password'));
        $this->em()->persist($user);
        $this->em()->flush();

        return $user;
    }

    private function createFile(User $user): File
    {
        $file = new File($user, Str::random(32));
        $file->updateFromUpload('docnalyze/users/'.$user->getId().'/contract', 'image', 'authenticated', 'contract', 'pdf', 1024, 1762542000, 'https://res.cloudinary.com/test-cloud/contract.pdf');
        $this->em()->persist($file);
        $this->em()->flush();

        return $file;
    }

    private function share(File $file, User $user): FileShare
    {
        $share = new FileShare($file, $user);
        $this->em()->persist($share);
        $this->em()->flush();

        return $share;
    }

    private function token(User $user): string
    {
        return auth('api')->login($user);
    }

    public function test_user_routes_require_a_token(): void
    {
        $this->getJson('/api/users/shared-with')->assertUnauthorized();
        $this->getJson('/api/users/lookup?email=bob@example.com')->assertUnauthorized();
    }

    public function test_lists_each_user_the_owner_shares_files_with_once(): void
    {
        $owner = $this->createUser('jane@example.com');
        $bob = $this->createUser('bob@example.com', 'Bob', 'Smith');
        $ann = $this->createUser('ann@example.com', 'Ann', 'Lee');
        $first = $this->createFile($owner);
        $second = $this->createFile($owner);
        $this->share($first, $bob);
        $this->share($second, $bob);
        $this->share($first, $ann);

        $this->withToken($this->token($owner))
            ->getJson('/api/users/shared-with')
            ->assertOk()
            ->assertJsonCount(2, 'users')
            ->assertJsonFragment(['id' => $bob->getId(), 'first_name' => 'Bob', 'last_name' => 'Smith', 'email' => 'bob@example.com'])
            ->assertJsonFragment(['id' => $ann->getId(), 'first_name' => 'Ann', 'last_name' => 'Lee', 'email' => 'ann@example.com'])
            ->assertJsonMissingPath('users.0.created_at');
    }

    public function test_shares_of_other_owners_are_not_listed(): void
    {
        $owner = $this->createUser('jane@example.com');
        $other = $this->createUser('other@example.com');
        $this->share($this->createFile($other), $this->createUser('bob@example.com'));
        // A file shared *with* the owner does not make its owner one of their recipients.
        $this->share($this->createFile($other), $owner);

        $this->withToken($this->token($owner))
            ->getJson('/api/users/shared-with')
            ->assertOk()
            ->assertExactJson(['users' => []]);
    }

    public function test_finds_a_single_user_by_exact_email(): void
    {
        $owner = $this->createUser('jane@example.com');
        $bob = $this->createUser('bob@example.com', 'Bob', 'Smith');

        $this->withToken($this->token($owner))
            ->getJson('/api/users/lookup?email=bob@example.com')
            ->assertOk()
            ->assertExactJson(['user' => ['id' => $bob->getId(), 'first_name' => 'Bob', 'last_name' => 'Smith', 'email' => 'bob@example.com']]);
    }

    public function test_partial_or_unknown_emails_find_nobody(): void
    {
        $owner = $this->createUser('jane@example.com');
        $this->createUser('bob@example.com');
        $this->withToken($this->token($owner));

        $this->getJson('/api/users/lookup?email=bob')->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->getJson('/api/users/lookup?email=ob@example.com')->assertNotFound();
        $this->getJson('/api/users/lookup?email=nobody@example.com')->assertNotFound();
        $this->getJson('/api/users/lookup')->assertUnprocessable()->assertJsonValidationErrors('email');
    }

    public function test_looking_up_ones_own_email_is_refused(): void
    {
        $owner = $this->createUser('jane@example.com');

        $this->withToken($this->token($owner))
            ->getJson('/api/users/lookup?email=jane@example.com')
            ->assertUnprocessable()
            ->assertJsonPath('message', 'You cannot share a file with yourself.');
    }
}
