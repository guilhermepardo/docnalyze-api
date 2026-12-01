<?php

namespace Tests\Feature;

use App\Entities\File;
use App\Entities\FileShare;
use App\Entities\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshDoctrineSchema;
use Tests\TestCase;

class UserSearchTest extends TestCase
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
        $this->getJson('/api/users?search=bob')->assertUnauthorized();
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

    /**
     * @return list<string>
     */
    private function searchEmails(User $user, string $search): array
    {
        return $this->withToken($this->token($user))
            ->getJson('/api/users?search='.urlencode($search))
            ->assertOk()
            ->json('users.*.email');
    }

    public function test_people_already_shared_with_are_found_by_name_or_partial_email(): void
    {
        $owner = $this->createUser('alice@example.com', 'Alice', 'Owner');
        $file = $this->createFile($owner);
        $this->share($file, $this->createUser('jane.smith@example.com', 'Jane', 'Smith'));
        $this->share($file, $this->createUser('bjones@corp.test', 'Bob', 'Jones'));

        $this->assertSame(['jane.smith@example.com'], $this->searchEmails($owner, 'jan'));
        $this->assertSame(['bjones@corp.test'], $this->searchEmails($owner, 'JONES'));
        $this->assertSame(['jane.smith@example.com'], $this->searchEmails($owner, 'jane smi'));
        $this->assertSame(['bjones@corp.test'], $this->searchEmails($owner, 'corp.te'));
        $this->assertSame([], $this->searchEmails($owner, 'nobody'));
    }

    public function test_anyone_else_is_found_only_by_their_exact_email(): void
    {
        $owner = $this->createUser('alice@example.com', 'Alice', 'Owner');
        $bob = $this->createUser('bob.smith@example.com', 'Bob', 'Smith');

        $this->assertSame([], $this->searchEmails($owner, 'bob'));
        $this->assertSame([], $this->searchEmails($owner, 'smith'));
        $this->assertSame([], $this->searchEmails($owner, 'bob.smith@example'));
        $this->assertSame([], $this->searchEmails($owner, 'ob.smith@example.com'));
        $this->assertSame(['bob.smith@example.com'], $this->searchEmails($owner, 'bob.smith@example.com'));
        $this->assertSame(['bob.smith@example.com'], $this->searchEmails($owner, '  Bob.Smith@Example.com '));

        $this->withToken($this->token($owner))
            ->getJson('/api/users?search=bob.smith@example.com')
            ->assertExactJson(['users' => [['id' => $bob->getId(), 'first_name' => 'Bob', 'last_name' => 'Smith', 'email' => 'bob.smith@example.com']]]);
    }

    public function test_someone_elses_recipients_are_not_searchable_by_name(): void
    {
        $owner = $this->createUser('alice@example.com', 'Alice', 'Owner');
        $other = $this->createUser('other@example.com', 'Other', 'Owner');
        $this->share($this->createFile($other), $this->createUser('carl@example.com', 'Carl', 'Doe'));
        // A file shared *with* the owner does not make its owner searchable by name either.
        $this->share($this->createFile($other), $owner);

        $this->assertSame([], $this->searchEmails($owner, 'carl'));
        $this->assertSame([], $this->searchEmails($owner, 'other'));
    }

    public function test_people_already_shared_with_come_first_then_by_name(): void
    {
        $owner = $this->createUser('alice@example.com', 'Alice', 'Owner');
        $file = $this->createFile($owner);
        $this->share($file, $this->createUser('zoe.doe@example.com', 'Zoe', 'Doe'));
        $this->share($file, $this->createUser('adam.doe@example.com', 'Adam', 'Doe'));
        // Not shared with, but typed exactly: listed after the people already shared with.
        $this->createUser('aaron@doe.example.com', 'Aaron', 'Zed');

        $this->assertSame(['adam.doe@example.com', 'zoe.doe@example.com'], $this->searchEmails($owner, 'doe'));
        $this->assertSame(['aaron@doe.example.com'], $this->searchEmails($owner, 'aaron@doe.example.com'));
    }

    public function test_the_searching_user_is_left_out(): void
    {
        $owner = $this->createUser('jane@example.com', 'Jane', 'Owner');

        $this->assertSame([], $this->searchEmails($owner, 'jane@example.com'));
    }

    public function test_like_wildcards_are_matched_literally(): void
    {
        $owner = $this->createUser('alice@example.com', 'Alice', 'Owner');
        $file = $this->createFile($owner);
        $this->share($file, $this->createUser('jane_doe@example.com'));
        $this->share($file, $this->createUser('johnxdoe@example.com', 'John'));

        $this->assertSame(['jane_doe@example.com'], $this->searchEmails($owner, '_doe@'));
        $this->assertSame([], $this->searchEmails($owner, '%%'));
    }

    public function test_results_are_limited(): void
    {
        $owner = $this->createUser('alice@example.com', 'Alice', 'Owner');
        $file = $this->createFile($owner);
        foreach (range(1, 12) as $n) {
            $this->share($file, $this->createUser("user{$n}@example.com", "User{$n}"));
        }

        $this->assertCount(10, $this->searchEmails($owner, 'doe'));
        $this->withToken($this->token($owner))->getJson('/api/users?search=doe&limit=3')->assertOk()->assertJsonCount(3, 'users');
    }

    public function test_search_text_is_validated(): void
    {
        $owner = $this->createUser('alice@example.com', 'Alice', 'Owner');
        $this->withToken($this->token($owner));

        $this->getJson('/api/users')->assertUnprocessable()->assertJsonValidationErrors('search');
        $this->getJson('/api/users?search=j')->assertUnprocessable()->assertJsonValidationErrors('search');
        $this->getJson('/api/users?search=jane&limit=100')->assertUnprocessable()->assertJsonValidationErrors('limit');
    }
}
