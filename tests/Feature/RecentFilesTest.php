<?php

namespace Tests\Feature;

use App\Entities\Activity;
use App\Entities\ActivityType;
use App\Entities\File;
use App\Entities\FileShare;
use App\Entities\Folder;
use App\Entities\User;
use DateTimeImmutable;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshDoctrineSchema;
use Tests\TestCase;

class RecentFilesTest extends TestCase
{
    use RefreshDoctrineSchema;

    private function createUser(string $email = 'jane@example.com'): User
    {
        $user = new User('Jane', 'Doe', $email, Hash::make('secret-password'));
        $this->em()->persist($user);
        $this->em()->flush();

        return $user;
    }

    private function createFile(User $user, string $name, ?Folder $folder = null, ?string $format = 'pdf'): File
    {
        $file = new File($user, Str::random(32));
        $file->updateFromUpload('docnalyze/users/'.$user->getId().'/'.$name, $format === null ? 'raw' : 'image', 'authenticated', $name, $format, 1024, 1762542000, 'https://res.cloudinary.com/test-cloud/'.$name);
        $file->placeIn($folder);
        $this->em()->persist($file);
        $this->em()->flush();

        return $file;
    }

    /**
     * Persist an activity and set its timestamp, which is otherwise the moment it is persisted.
     */
    private function recordAt(string $accessedAt, Activity $activity): void
    {
        $this->em()->persist($activity);
        $this->em()->flush();
        $this->em()->createQuery('UPDATE '.Activity::class.' activity SET activity.occurredAt = :at WHERE activity.id = :id')
            ->setParameter('at', new DateTimeImmutable($accessedAt), 'datetime_immutable')
            ->setParameter('id', $activity->getId())
            ->execute();
        $this->em()->refresh($activity);
    }

    public function test_recent_files_require_a_token(): void
    {
        $this->getJson('/api/files/recent')->assertUnauthorized();
    }

    public function test_user_lists_opened_files_most_recent_first(): void
    {
        $user = $this->createUser();
        $other = $this->createUser('other@example.com');
        $invoices = new Folder($user, null, 'invoices');
        $this->em()->persist($invoices);
        $contract = $this->createFile($user, 'contract', $invoices);
        $receipt = $this->createFile($user, 'receipt');
        $unopened = $this->createFile($user, 'unopened');
        $this->em()->persist(new Activity(ActivityType::FileMoved, $user, $unopened));
        $openedByOtherOnly = $this->createFile($user, 'opened-by-other');
        $otherUsersFolder = new Folder($other, null, 'private');
        $this->em()->persist($otherUsersFolder);
        $shared = $this->createFile($other, 'shared', $otherUsersFolder);
        $this->em()->persist(new FileShare($shared, $user));
        $this->em()->flush();

        $this->recordAt('2026-11-01 09:00:00', new Activity(ActivityType::FileOpened, $user, $contract));
        $this->recordAt('2026-11-03 09:00:00', new Activity(ActivityType::FileOpened, $user, $receipt));
        $this->recordAt('2026-11-04 09:00:00', new Activity(ActivityType::FileOpened, $user, $contract));
        $this->recordAt('2026-11-02 09:00:00', new Activity(ActivityType::FileOpened, $user, $shared));
        $this->recordAt('2026-11-05 09:00:00', new Activity(ActivityType::FileOpened, $other, $openedByOtherOnly));
        $this->recordAt('2026-11-06 09:00:00', new Activity(ActivityType::FileOpened, $other, $contract));
        $this->recordAt('2026-11-07 09:00:00', new Activity(ActivityType::FileOpened, $other, $shared));
        $this->em()->clear();

        $files = $this->withToken(auth('api')->login($user))
            ->getJson('/api/files/recent')
            ->assertOk()
            ->json('files');

        $this->assertSame([$contract->getId(), $openedByOtherOnly->getId(), $receipt->getId(), $shared->getId()], array_column($files, 'id'));
        $this->assertSame(['2026-11-06T09:00:00+00:00', '2026-11-05T09:00:00+00:00', '2026-11-03T09:00:00+00:00', '2026-11-02T09:00:00+00:00'], array_column($files, 'last_accessed_at'));
        $this->assertSame($invoices->getId(), $files[0]['folder_id']);
        $this->assertSame($user->getId(), $files[0]['owner']['id']);
        $this->assertSame($other->getId(), $files[3]['owner']['id']);
        $this->assertArrayNotHasKey('folder_id', $files[3], 'Another user\'s folder is not exposed.');
        $this->assertSame('contract', $files[0]['upload_id']);
        $this->assertArrayNotHasKey('upload_id', $files[3]);
        foreach ($files as $file) {
            $this->assertArrayNotHasKey('secure_url', $file);
            $this->assertArrayNotHasKey('user_id', $file);
            $this->assertArrayNotHasKey('public_id', $file, 'It contains the path the file is stored at.');
        }
        $this->assertNotContains($unopened->getId(), array_column($files, 'id'));
    }

    public function test_the_type_of_a_shared_raw_file_is_known_without_its_public_id(): void
    {
        $owner = $this->createUser('owner@example.com');
        $recipient = $this->createUser();
        $file = $this->createFile($owner, 'contract.docx', format: null);
        $this->em()->persist(new FileShare($file, $recipient));
        $this->em()->persist(new Activity(ActivityType::FileOpened, $recipient, $file));
        $this->em()->flush();

        $this->withToken(auth('api')->login($recipient));

        foreach (['/api/files/recent', '/api/files/shared'] as $url) {
            $this->getJson($url)
                ->assertOk()
                ->assertJsonPath('files.0.format', 'docx')
                ->assertJsonMissingPath('files.0.public_id');
        }
    }

    public function test_files_whose_share_was_revoked_are_left_out(): void
    {
        $user = $this->createUser();
        $owner = $this->createUser('owner@example.com');
        $file = $this->createFile($owner, 'contract');
        $this->recordAt('2026-11-01 09:00:00', new Activity(ActivityType::FileOpened, $user, $file));

        $this->withToken(auth('api')->login($user))
            ->getJson('/api/files/recent')
            ->assertOk()
            ->assertExactJson(['files' => []]);
    }

    public function test_limit_caps_the_number_of_files(): void
    {
        $user = $this->createUser();
        foreach (['a', 'b', 'c'] as $day => $name) {
            $this->recordAt('2026-11-0'.($day + 1).' 09:00:00', new Activity(ActivityType::FileOpened, $user, $this->createFile($user, $name)));
        }
        $token = auth('api')->login($user);

        $files = $this->withToken($token)->getJson('/api/files/recent?limit=2')->assertOk()->json('files');
        $this->assertSame(['c', 'b'], array_column($files, 'original_filename'));

        $this->withToken($token)->getJson('/api/files/recent?limit=0')->assertUnprocessable()->assertJsonValidationErrors('limit');
        $this->withToken($token)->getJson('/api/files/recent?limit=51')->assertUnprocessable()->assertJsonValidationErrors('limit');
    }

    /**
     * The user's own pdf and docx files and a pdf and doc shared with them, opened on consecutive days.
     *
     * @return array{0: User, 1: array<string, File>}
     */
    private function createOpenedOwnAndSharedFiles(): array
    {
        $user = $this->createUser();
        $other = $this->createUser('other@example.com');
        $files = [
            'own-pdf' => $this->createFile($user, 'own-pdf'),
            'shared-pdf' => $this->createFile($other, 'shared-pdf'),
            'own-docx' => $this->createFile($user, 'own-docx', format: 'docx'),
            'shared-doc' => $this->createFile($other, 'shared-doc', format: 'doc'),
        ];
        $this->em()->persist(new FileShare($files['shared-pdf'], $user));
        $this->em()->persist(new FileShare($files['shared-doc'], $user));
        $this->em()->flush();

        $day = 1;
        foreach ($files as $file) {
            $this->recordAt('2026-11-0'.$day++.' 09:00:00', new Activity(ActivityType::FileOpened, $user, $file));
        }
        $this->em()->clear();

        return [$user, $files];
    }

    /**
     * @return list<string>
     */
    private function recentFileNames(User $user, string $query = ''): array
    {
        return array_column($this->withToken(auth('api')->login($user))->getJson('/api/files/recent'.$query)->assertOk()->json('files'), 'original_filename');
    }

    public function test_by_default_own_and_shared_files_of_every_format_are_listed_newest_first(): void
    {
        [$user] = $this->createOpenedOwnAndSharedFiles();

        $this->assertSame(['shared-doc', 'own-docx', 'shared-pdf', 'own-pdf'], $this->recentFileNames($user));
    }

    public function test_default_limit_is_twenty_files(): void
    {
        $user = $this->createUser();
        for ($minute = 10; $minute < 31; $minute++) {
            $this->recordAt("2026-11-01 09:{$minute}:00", new Activity(ActivityType::FileOpened, $user, $this->createFile($user, "file-{$minute}")));
        }

        $names = $this->recentFileNames($user);

        $this->assertCount(20, $names);
        $this->assertSame('file-30', $names[0]);
        $this->assertNotContains('file-10', $names);
    }

    public function test_files_are_filtered_by_format(): void
    {
        [$user] = $this->createOpenedOwnAndSharedFiles();

        $this->assertSame(['shared-pdf', 'own-pdf'], $this->recentFileNames($user, '?format=PDF'));
        $this->assertSame(['shared-doc', 'own-docx'], $this->recentFileNames($user, '?format=docx,doc'));
        $this->assertSame(['own-docx', 'own-pdf'], $this->recentFileNames($user, '?format[]=docx&format[]=pdf&ownership=own'));
        $this->assertSame([], $this->recentFileNames($user, '?format=png'));
    }

    public function test_files_are_filtered_by_ownership(): void
    {
        [$user] = $this->createOpenedOwnAndSharedFiles();

        $this->assertSame(['own-docx', 'own-pdf'], $this->recentFileNames($user, '?ownership=own'));
        $this->assertSame(['shared-doc', 'shared-pdf'], $this->recentFileNames($user, '?ownership=shared'));
    }

    public function test_files_are_ordered_by_last_access_ascending_or_descending(): void
    {
        [$user] = $this->createOpenedOwnAndSharedFiles();

        $this->assertSame(['own-pdf', 'shared-pdf', 'own-docx', 'shared-doc'], $this->recentFileNames($user, '?order=asc'));
        $this->assertSame(['shared-doc', 'own-docx', 'shared-pdf', 'own-pdf'], $this->recentFileNames($user, '?order=desc'));
        $this->assertSame(['own-pdf', 'shared-pdf'], $this->recentFileNames($user, '?order=asc&limit=2'));
    }

    public function test_invalid_filters_are_rejected(): void
    {
        $token = auth('api')->login($this->createUser());

        $this->withToken($token)->getJson('/api/files/recent?ownership=everyone')->assertUnprocessable()->assertJsonValidationErrors('ownership');
        $this->withToken($token)->getJson('/api/files/recent?order=newest')->assertUnprocessable()->assertJsonValidationErrors('order');
        $this->withToken($token)->getJson('/api/files/recent?format='.str_repeat('x', 33))->assertUnprocessable()->assertJsonValidationErrors('format.0');
    }

    /**
     * @return array{0: User, 1: User, 2: File}
     */
    private function shareThroughTheApi(): array
    {
        $owner = $this->createUser('owner@example.com');
        $recipient = $this->createUser('bob@example.com');
        $file = $this->createFile($owner, 'contract');

        $this->withToken(auth('api')->login($owner))
            ->postJson("/api/files/{$file->getId()}/shares", ['email' => 'bob@example.com'])
            ->assertCreated();
        $this->em()->clear();

        return [$owner, $recipient, $file];
    }

    /**
     * @return array<string, mixed>
     */
    private function onlyRecentFile(User $user): array
    {
        $files = $this->withToken(auth('api')->login($user))->getJson('/api/files/recent')->assertOk()->json('files');
        $this->assertCount(1, $files);

        return $files[0];
    }

    public function test_sharing_a_file_lists_it_for_the_owner_and_the_recipient(): void
    {
        [$owner, $recipient, $file] = $this->shareThroughTheApi();
        $bystander = $this->createUser('carl@example.com');

        foreach ([$owner, $recipient] as $user) {
            $recent = $this->onlyRecentFile($user);
            $this->assertSame($file->getId(), $recent['id']);
            $this->assertSame('shared', $recent['last_activity']['type']);
            $this->assertSame($owner->getId(), $recent['last_activity']['user']['id']);
            $this->assertSame($recipient->getId(), $recent['last_activity']['shared_with']['id']);
            $this->assertSame($recent['last_accessed_at'], $recent['last_activity']['at']);
        }

        $this->assertSame([], $this->recentFileNames($bystander));
    }

    public function test_the_latest_action_is_the_one_reported(): void
    {
        [$owner, $recipient, $file] = $this->shareThroughTheApi();
        $this->recordAt('2099-01-01 09:00:00', new Activity(ActivityType::FileOpened, $this->em()->find(User::class, $recipient->getId()), $this->em()->find(File::class, $file->getId())));

        $recipientsView = $this->onlyRecentFile($recipient);
        $this->assertSame('opened', $recipientsView['last_activity']['type']);
        $this->assertSame($recipient->getId(), $recipientsView['last_activity']['user']['id']);
        $this->assertNull($recipientsView['last_activity']['shared_with']);
        $this->assertSame('2099-01-01T09:00:00+00:00', $recipientsView['last_accessed_at']);

        $ownersView = $this->onlyRecentFile($owner);
        $this->assertSame('opened', $ownersView['last_activity']['type']);
        $this->assertSame('bob@example.com', $ownersView['last_activity']['user']['email']);
    }

    public function test_only_the_owner_sees_who_else_opened_a_file_but_everyone_with_access_sees_comments(): void
    {
        [$owner, $recipient, $file] = $this->shareThroughTheApi();
        $other = $this->createUser('carl@example.com');
        $file = $this->em()->find(File::class, $file->getId());
        $this->em()->persist(new FileShare($file, $other));
        $this->em()->flush();
        $this->recordAt('2099-01-01 09:00:00', new Activity(ActivityType::FileOpened, $other, $file));

        $this->assertSame($other->getId(), $this->onlyRecentFile($owner)['last_activity']['user']['id']);
        $this->assertSame('shared', $this->onlyRecentFile($recipient)['last_activity']['type']);

        $this->recordAt('2099-01-02 09:00:00', new Activity(ActivityType::FileCommented, $other, $file));

        foreach ([$owner, $recipient, $other] as $user) {
            $activity = $this->onlyRecentFile($user)['last_activity'];
            $this->assertSame('commented', $activity['type']);
            $this->assertSame($other->getId(), $activity['user']['id']);
            $this->assertSame($user !== $recipient, array_key_exists('email', $activity['user']), 'Only the owner knows the emails of the others with access.');
        }

        $this->assertSame([], $this->recentFileNames($this->createUser('eve@example.com')));
    }

    public function test_removing_access_is_listed_for_the_owner_and_hides_the_file_from_the_recipient(): void
    {
        [$owner, $recipient, $file] = $this->shareThroughTheApi();

        $this->withToken(auth('api')->login($owner))
            ->deleteJson("/api/files/{$file->getId()}/shares/{$recipient->getId()}")
            ->assertNoContent();

        $this->assertSame([], $this->recentFileNames($recipient));

        $ownersView = $this->onlyRecentFile($owner);
        $this->assertSame('unshared', $ownersView['last_activity']['type']);
        $this->assertSame($owner->getId(), $ownersView['last_activity']['user']['id']);
        $this->assertSame($recipient->getId(), $ownersView['last_activity']['shared_with']['id']);
    }

    public function test_sharing_again_after_removing_access_lists_the_file_for_the_recipient_again(): void
    {
        [$owner, $recipient, $file] = $this->shareThroughTheApi();
        $token = auth('api')->login($owner);

        $this->withToken($token)->deleteJson("/api/files/{$file->getId()}/shares/{$recipient->getId()}")->assertNoContent();
        $this->withToken($token)->postJson("/api/files/{$file->getId()}/shares", ['email' => 'bob@example.com'])->assertCreated();

        $this->assertSame('shared', $this->onlyRecentFile($recipient)['last_activity']['type']);
    }

    public function test_a_share_is_not_reported_as_the_file_being_opened_in_documents(): void
    {
        [$owner] = $this->shareThroughTheApi();

        $this->assertCount(1, $this->em()->getRepository(Activity::class)->findBy(['type' => ActivityType::FileShared]));
        $this->withToken(auth('api')->login($owner))
            ->getJson('/api/folders')
            ->assertOk()
            ->assertJsonPath('items.0.name', 'contract')
            ->assertJsonPath('items.0.last_interaction', null);
    }
}
