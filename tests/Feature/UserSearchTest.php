<?php

namespace Tests\Feature;

use App\Entities\File;
use App\Entities\FileShare;
use App\Entities\User;
use App\Entities\UserContact;
use App\Services\Users\ContactService;
use DateTimeImmutable;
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

    /**
     * Shares like the API does: the share, plus the two users becoming contacts of each other.
     */
    private function share(File $file, User $user): FileShare
    {
        $share = new FileShare($file, $user);
        $this->em()->persist($share);
        app(ContactService::class)->connect($file->getUser(), $user);
        $this->em()->flush();

        return $share;
    }

    private function token(User $user): string
    {
        return auth('api')->login($user);
    }

    public function test_user_routes_require_a_token(): void
    {
        $this->getJson('/api/users/contacts')->assertUnauthorized();
        $this->getJson('/api/users?search=bob')->assertUnauthorized();
    }

    public function test_lists_each_contact_once(): void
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
            ->getJson('/api/users/contacts')
            ->assertOk()
            ->assertJsonCount(2, 'users')
            ->assertJsonFragment(['id' => $bob->getId(), 'first_name' => 'Bob', 'last_name' => 'Smith', 'email' => 'bob@example.com'])
            ->assertJsonFragment(['id' => $ann->getId(), 'first_name' => 'Ann', 'last_name' => 'Lee', 'email' => 'ann@example.com'])
            ->assertJsonMissingPath('users.0.created_at');
    }

    public function test_people_who_shared_a_file_with_the_user_are_contacts_but_their_recipients_are_not(): void
    {
        $owner = $this->createUser('jane@example.com');
        $other = $this->createUser('other@example.com');
        $this->share($this->createFile($other), $this->createUser('bob@example.com'));
        $this->share($this->createFile($other), $owner);

        $this->assertSame(['other@example.com'], $this->withToken($this->token($owner))->getJson('/api/users/contacts')->assertOk()->json('users.*.email'));
    }

    /**
     * Backdate a contact entry of the user with this email (in every owner's list), which is otherwise the moment of the latest interaction.
     */
    private function setLastInteractionAt(string $at, string $contactEmail): void
    {
        $this->em()->createQuery('UPDATE '.UserContact::class.' c SET c.lastInteractionAt = :at WHERE c.contact = :contact')
            ->setParameter('at', new DateTimeImmutable($at), 'datetime_immutable')
            ->setParameter('contact', $this->em()->getRepository(User::class)->findOneBy(['email' => $contactEmail]))
            ->execute();
        $this->em()->clear();
    }

    public function test_contacts_are_kept_after_every_share_is_removed_and_listed_by_latest_share(): void
    {
        $owner = $this->createUser('jane@example.com');
        $this->createUser('bob@example.com', 'Bob', 'Smith');
        $this->createUser('ann@example.com', 'Ann', 'Lee');
        $file = $this->createFile($owner);
        $token = $this->token($owner);
        $url = "/api/files/{$file->getId()}/shares";

        $bobId = $this->withToken($token)->postJson($url, ['email' => 'bob@example.com'])->assertCreated()->json('share.user.id');
        $this->withToken($token)->postJson($url, ['email' => 'ann@example.com'])->assertCreated();
        $this->setLastInteractionAt('2026-11-01 09:00:00', 'bob@example.com');
        $this->setLastInteractionAt('2026-11-02 09:00:00', 'ann@example.com');
        $this->withToken($token)->deleteJson("{$url}/{$bobId}")->assertNoContent();
        $this->assertSame(0, count($this->em()->getRepository(FileShare::class)->findBy(['user' => $bobId])));

        $this->assertSame(['ann@example.com', 'bob@example.com'], $this->withToken($token)->getJson('/api/users/contacts')->json('users.*.email'));
        $this->assertSame(['bob@example.com'], $this->searchEmails($owner, 'smi'));

        // Sharing with Bob again moves him back to the top.
        $this->withToken($token)->postJson($url, ['email' => 'bob@example.com'])->assertCreated();
        $this->assertSame(['bob@example.com', 'ann@example.com'], $this->withToken($token)->getJson('/api/users/contacts')->json('users.*.email'));

        // The recipient gets the owner as a contact too.
        $this->assertSame(['jane@example.com'], $this->withToken($this->token($this->em()->find(User::class, $bobId)))->getJson('/api/users/contacts')->json('users.*.email'));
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

    public function test_someone_elses_contacts_are_not_searchable_by_name(): void
    {
        $owner = $this->createUser('alice@example.com', 'Alice', 'Owner');
        $other = $this->createUser('other@example.com', 'Other', 'Person');
        $this->share($this->createFile($other), $this->createUser('carl@example.com', 'Carl', 'Doe'));
        // Someone who shared a file with the owner is the owner's contact, found by name.
        $this->share($this->createFile($other), $owner);

        $this->assertSame([], $this->searchEmails($owner, 'carl'));
        $this->assertSame(['other@example.com'], $this->searchEmails($owner, 'person'));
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
