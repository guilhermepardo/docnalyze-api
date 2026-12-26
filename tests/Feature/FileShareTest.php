<?php

namespace Tests\Feature;

use App\Entities\File;
use App\Entities\FileShare;
use App\Entities\User;
use App\Events\FileShareChanged;
use App\Jobs\SendFileSharedEmail;
use App\Notifications\FileSharedNotification;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Concerns\RefreshDoctrineSchema;
use Tests\TestCase;

class FileShareTest extends TestCase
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

    private function createUser(string $email): User
    {
        $user = new User(Str::before($email, '@'), 'Doe', $email, Hash::make('secret-password'));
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

    private function shareCount(): int
    {
        $this->em()->clear();

        return count($this->em()->getRepository(FileShare::class)->findAll());
    }

    public function test_share_routes_require_a_token(): void
    {
        $fileId = Str::uuid7();

        $this->getJson('/api/files/shared')->assertUnauthorized();
        $this->getJson("/api/files/{$fileId}/shares")->assertUnauthorized();
        $this->postJson("/api/files/{$fileId}/shares", ['email' => 'bob@example.com'])->assertUnauthorized();
        $this->deleteJson("/api/files/{$fileId}/shares/".Str::uuid7())->assertUnauthorized();
    }

    public function test_owner_shares_a_file_and_the_recipient_can_open_it(): void
    {
        $owner = $this->createUser('jane@example.com');
        $recipient = $this->createUser('bob@example.com');
        $file = $this->createFile($owner);

        $this->withToken($this->token($owner))
            ->postJson("/api/files/{$file->getId()}/shares", ['email' => 'bob@example.com'])
            ->assertCreated()
            ->assertJsonPath('share.file_id', $file->getId())
            ->assertJsonPath('share.user.id', $recipient->getId())
            ->assertJsonPath('share.user.email', 'bob@example.com');

        $this->assertSame(1, $this->shareCount());

        Http::fake(fn (Request $request) => Http::response(['pageCount' => 1, 'hashId' => json_decode($request->body(), true)['hashId']], 200));

        $this->withToken($this->token($recipient))
            ->postJson('/api/pdfviewer/Load', ['document' => $file->getId(), 'isFileName' => 'true'])
            ->assertOk();
    }

    public function test_owner_lists_who_a_file_is_shared_with(): void
    {
        $owner = $this->createUser('jane@example.com');
        $file = $this->createFile($owner);
        $this->share($file, $this->createUser('bob@example.com'));
        $this->share($file, $this->createUser('ann@example.com'));

        $this->withToken($this->token($owner))
            ->getJson("/api/files/{$file->getId()}/shares")
            ->assertOk()
            ->assertJsonCount(2, 'shares')
            ->assertJsonPath('shares.0.user.email', 'bob@example.com')
            ->assertJsonPath('shares.1.user.email', 'ann@example.com');
    }

    public function test_sharing_is_refused_for_unknown_users_the_owner_and_duplicates(): void
    {
        $owner = $this->createUser('jane@example.com');
        $file = $this->createFile($owner);
        $this->share($file, $this->createUser('bob@example.com'));
        $url = "/api/files/{$file->getId()}/shares";
        $token = $this->token($owner);

        $this->withToken($token)->postJson($url, ['email' => 'nobody@example.com'])->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->withToken($token)->postJson($url, ['email' => 'jane@example.com'])->assertUnprocessable();
        $this->withToken($token)->postJson($url, ['email' => 'bob@example.com'])->assertConflict();

        $this->assertSame(1, $this->shareCount());
    }

    public function test_only_the_owner_manages_a_files_shares(): void
    {
        $owner = $this->createUser('jane@example.com');
        $recipient = $this->createUser('bob@example.com');
        $file = $this->createFile($owner);
        $this->share($file, $recipient);
        $token = $this->token($recipient);

        $this->withToken($token)->getJson("/api/files/{$file->getId()}/shares")->assertNotFound();
        $this->withToken($token)->postJson("/api/files/{$file->getId()}/shares", ['email' => 'jane@example.com'])->assertNotFound();
        $this->withToken($token)->deleteJson("/api/files/{$file->getId()}/shares/{$recipient->getId()}")->assertNotFound();

        $this->assertSame(1, $this->shareCount());
    }

    public function test_revoked_users_can_no_longer_open_the_file(): void
    {
        $owner = $this->createUser('jane@example.com');
        $recipient = $this->createUser('bob@example.com');
        $file = $this->createFile($owner);
        $this->share($file, $recipient);

        $this->withToken($this->token($owner))
            ->deleteJson("/api/files/{$file->getId()}/shares/{$recipient->getId()}")
            ->assertNoContent();

        $this->assertSame(0, $this->shareCount());

        Http::fake();

        $this->withToken($this->token($recipient))
            ->postJson('/api/pdfviewer/Load', ['document' => $file->getId(), 'isFileName' => 'true'])
            ->assertNotFound();

        Http::assertNothingSent();
    }

    public function test_user_lists_files_shared_with_them_without_the_permanent_url(): void
    {
        $owner = $this->createUser('jane@example.com');
        $recipient = $this->createUser('bob@example.com');
        $sharedFile = $this->createFile($owner);
        $this->createFile($owner);
        $this->share($sharedFile, $recipient);

        $this->withToken($this->token($recipient))
            ->getJson('/api/files/shared')
            ->assertOk()
            ->assertJsonCount(1, 'files')
            ->assertJsonPath('files.0.id', $sharedFile->getId())
            ->assertJsonPath('files.0.owner.email', 'jane@example.com')
            ->assertJsonMissingPath('files.0.secure_url')
            ->assertJsonMissingPath('files.0.public_id')
            ->assertJsonMissingPath('files.0.user_id')
            ->assertJsonMissingPath('files.0.folder_id');

        $this->withToken($this->token($owner))->getJson('/api/files/shared')->assertOk()->assertJsonCount(0, 'files');
    }

    public function test_the_recipient_is_notified_when_a_file_is_shared_with_them_or_their_access_is_removed(): void
    {
        Event::fake([FileShareChanged::class]);
        $owner = $this->createUser('jane@example.com');
        $recipient = $this->createUser('bob@example.com');
        $file = $this->createFile($owner);
        $token = $this->token($owner);

        $this->withToken($token)->postJson("/api/files/{$file->getId()}/shares", ['email' => 'bob@example.com'])->assertCreated();
        $this->withToken($token)->deleteJson("/api/files/{$file->getId()}/shares/{$recipient->getId()}")->assertNoContent();

        Event::assertDispatchedTimes(FileShareChanged::class, 2);
        foreach ([FileShareChanged::ACTION_SHARED, FileShareChanged::ACTION_UNSHARED] as $action) {
            Event::assertDispatched(fn (FileShareChanged $event): bool => $event->action === $action
                && $event->broadcastOn()[0]->name === 'private-users.'.$recipient->getId()
                && $event->broadcastAs() === 'file.share'
                && $event->broadcastWith() === ['file_id' => $file->getId(), 'action' => $action]);
        }
    }

    public function test_nobody_is_notified_when_the_share_is_refused(): void
    {
        Event::fake([FileShareChanged::class]);
        $owner = $this->createUser('jane@example.com');
        $recipient = $this->createUser('bob@example.com');
        $file = $this->createFile($owner);
        $this->share($file, $recipient);
        $token = $this->token($owner);

        $this->withToken($token)->postJson("/api/files/{$file->getId()}/shares", ['email' => 'bob@example.com'])->assertConflict();
        $this->withToken($token)->deleteJson("/api/files/{$file->getId()}/shares/".Str::uuid7())->assertNotFound();
        $this->withToken($this->token($recipient))->deleteJson("/api/files/{$file->getId()}/shares/{$recipient->getId()}")->assertNotFound();

        Event::assertNotDispatched(FileShareChanged::class);
    }

    public function test_sharing_queues_an_email_to_the_recipient(): void
    {
        Queue::fake();
        $owner = $this->createUser('jane@example.com');
        $recipient = $this->createUser('bob@example.com');
        $file = $this->createFile($owner);

        $this->withToken($this->token($owner))
            ->postJson("/api/files/{$file->getId()}/shares", ['email' => 'bob@example.com'])
            ->assertCreated();

        Queue::assertPushed(SendFileSharedEmail::class, fn (SendFileSharedEmail $job): bool => $job->fileId === $file->getId() && $job->recipientId === $recipient->getId());
        Queue::assertCount(1);
    }

    public function test_the_queued_job_emails_the_recipient_a_link_to_view_the_file(): void
    {
        Notification::fake();
        config(['app.frontend_url' => 'https://app.example.com/', 'app.name' => 'Docnalyze']);
        $owner = new User('Jane', 'Doe', 'jane@example.com', 'hash');
        $this->em()->persist($owner);
        $recipient = $this->createUser('bob@example.com');
        $file = $this->createFile($owner);
        $this->share($file, $recipient);

        app()->call([new SendFileSharedEmail($file->getId(), $recipient->getId()), 'handle']);

        Notification::assertSentTo($recipient, FileSharedNotification::class, function (FileSharedNotification $notification) use ($recipient, $file): bool {
            $mail = $notification->toMail($recipient);

            return $mail->subject === 'Jane Doe shared "contract.pdf" with you'
                && $mail->actionUrl === "https://app.example.com/documents/{$file->getId()}/view?name=contract"
                && str_contains(implode(' ', $mail->introLines), 'jane@example.com');
        });
        Notification::assertCount(1);
    }

    public function test_the_queued_job_sends_nothing_once_the_share_is_removed(): void
    {
        Notification::fake();
        $owner = $this->createUser('jane@example.com');
        $recipient = $this->createUser('bob@example.com');
        $file = $this->createFile($owner);
        $this->em()->remove($this->share($file, $recipient));
        $this->em()->flush();

        app()->call([new SendFileSharedEmail($file->getId(), $recipient->getId()), 'handle']);

        Notification::assertNothingSent();
    }

    public function test_the_link_opens_the_viewer_for_the_files_type(): void
    {
        config(['app.frontend_url' => 'https://app.example.com']);
        $owner = $this->createUser('jane@example.com');
        $file = new File($owner, Str::random(32));
        $file->updateFromUpload('docnalyze/users/'.$owner->getId().'/q3 report.docx', 'raw', 'authenticated', 'q3 report', null, 1024, 1762542000, 'https://res.cloudinary.com/test-cloud/report.docx');

        $this->assertSame(
            "https://app.example.com/documents/{$file->getId()}/document?name=q3+report",
            (new FileSharedNotification($file, $owner))->viewUrl(),
        );
    }

    public function test_nobody_is_emailed_when_the_share_is_refused(): void
    {
        Queue::fake();
        $owner = $this->createUser('jane@example.com');
        $file = $this->createFile($owner);
        $this->share($file, $this->createUser('bob@example.com'));
        $token = $this->token($owner);

        $this->withToken($token)->postJson("/api/files/{$file->getId()}/shares", ['email' => 'bob@example.com'])->assertConflict();
        $this->withToken($token)->postJson("/api/files/{$file->getId()}/shares", ['email' => 'jane@example.com'])->assertUnprocessable();
        $this->withToken($token)->postJson("/api/files/{$file->getId()}/shares", ['email' => 'nobody@example.com'])->assertUnprocessable();

        Queue::assertNothingPushed();
    }

    public function test_a_failure_to_queue_the_email_does_not_undo_the_share(): void
    {
        Bus::shouldReceive('dispatch')->andThrow(new RuntimeException('The queue is down.'));
        $owner = $this->createUser('jane@example.com');
        $this->createUser('bob@example.com');
        $file = $this->createFile($owner);

        $this->withToken($this->token($owner))
            ->postJson("/api/files/{$file->getId()}/shares", ['email' => 'bob@example.com'])
            ->assertCreated();

        $this->assertSame(1, $this->shareCount());
    }
}
