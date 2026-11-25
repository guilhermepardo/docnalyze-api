<?php

namespace Tests\Feature;

use App\Entities\File;
use App\Entities\Folder;
use App\Entities\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\RefreshDoctrineSchema;
use Tests\TestCase;

class CloudinaryUploadWebhookTest extends TestCase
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

    private function createUser(): User
    {
        $user = new User('Jane', 'Doe', 'jane@example.com', Hash::make('secret-password'));
        $this->em()->persist($user);
        $this->em()->flush();

        return $user;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function uploadNotification(string $folder, array $overrides = []): array
    {
        return array_merge([
            'notification_type' => 'upload',
            'asset_id' => '3515c6000a548515f1134043f9785c2f',
            'public_id' => $folder.'/contract',
            'version' => 1762542000,
            'resource_type' => 'image',
            'type' => 'upload',
            'format' => 'pdf',
            'bytes' => 48213,
            'original_filename' => 'contract',
            'secure_url' => 'https://res.cloudinary.com/test-cloud/image/upload/v1762542000/'.$folder.'/contract.pdf',
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function sendWebhook(array $payload, ?string $signature = null, ?int $timestamp = null): TestResponse
    {
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $timestamp ??= time();

        return $this->call('POST', '/api/upload', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_CLD_TIMESTAMP' => (string) $timestamp,
            'HTTP_X_CLD_SIGNATURE' => $signature ?? sha1($body.$timestamp.'test-secret'),
        ], content: $body);
    }

    public function test_upload_notification_stores_the_file_for_the_user_owning_the_folder(): void
    {
        $user = $this->createUser();
        $folder = 'docnalyze/users/'.$user->getId();

        $this->sendWebhook($this->uploadNotification($folder))
            ->assertCreated()
            ->assertJsonPath('file.user_id', $user->getId())
            ->assertJsonPath('file.public_id', $folder.'/contract')
            ->assertJsonPath('file.original_filename', 'contract')
            ->assertJsonPath('file.bytes', 48213);

        $this->em()->clear();
        $file = $this->em()->getRepository(File::class)->findOneBy(['assetId' => '3515c6000a548515f1134043f9785c2f']);

        $this->assertNotNull($file);
        $this->assertSame($user->getId(), $file->getUser()->getId());
        $this->assertSame('pdf', $file->getFormat());
    }

    public function test_user_is_resolved_from_the_asset_folder_in_dynamic_folder_mode(): void
    {
        $user = $this->createUser();

        $this->sendWebhook($this->uploadNotification('ignored', [
            'public_id' => 'contract',
            'asset_folder' => 'docnalyze/users/'.$user->getId(),
        ]))
            ->assertCreated()
            ->assertJsonPath('file.user_id', $user->getId());
    }

    public function test_upload_into_the_users_root_folder_has_no_folder(): void
    {
        $user = $this->createUser();

        $this->sendWebhook($this->uploadNotification('docnalyze/users/'.$user->getId()))
            ->assertCreated()
            ->assertJsonPath('file.folder_id', null);
    }

    public function test_upload_into_an_existing_subfolder_is_placed_in_that_folder(): void
    {
        $user = $this->createUser();
        $folder = new Folder($user, null, 'invoices');
        $this->em()->persist($folder);
        $this->em()->flush();

        $this->sendWebhook($this->uploadNotification('docnalyze/users/'.$user->getId().'/invoices'))
            ->assertCreated()
            ->assertJsonPath('file.user_id', $user->getId())
            ->assertJsonPath('file.folder_id', $folder->getId());

        $this->assertCount(1, $this->em()->getRepository(Folder::class)->findAll());
    }

    public function test_upload_into_a_folder_created_outside_the_app_adds_it_to_the_folder_tree(): void
    {
        $user = $this->createUser();

        $response = $this->sendWebhook($this->uploadNotification('docnalyze/users/'.$user->getId().'/invoices/2026'))
            ->assertCreated()
            ->assertJsonPath('file.user_id', $user->getId());

        $this->em()->clear();
        $folder = $this->em()->getRepository(Folder::class)->findOneBy(['path' => 'invoices/2026']);

        $this->assertNotNull($folder);
        $this->assertSame($folder->getId(), $response->json('file.folder_id'));
        $this->assertSame('invoices', $folder->getParent()?->getPath());
        $this->assertSame($user->getId(), $folder->getUser()->getId());
    }

    public function test_redelivered_or_overwritten_upload_updates_the_existing_file(): void
    {
        $user = $this->createUser();
        $folder = 'docnalyze/users/'.$user->getId();

        $this->sendWebhook($this->uploadNotification($folder))->assertCreated();
        $this->sendWebhook($this->uploadNotification($folder, ['version' => 1762549999, 'bytes' => 51000]))
            ->assertOk()
            ->assertJsonPath('file.version', 1762549999)
            ->assertJsonPath('file.bytes', 51000);

        $this->assertCount(1, $this->em()->getRepository(File::class)->findAll());
    }

    public function test_notification_with_an_invalid_signature_is_rejected(): void
    {
        $user = $this->createUser();

        $this->sendWebhook($this->uploadNotification('docnalyze/users/'.$user->getId()), signature: sha1('forged'))
            ->assertForbidden();

        $this->assertCount(0, $this->em()->getRepository(File::class)->findAll());
    }

    public function test_notification_with_an_expired_timestamp_is_rejected(): void
    {
        $user = $this->createUser();

        $this->sendWebhook($this->uploadNotification('docnalyze/users/'.$user->getId()), timestamp: time() - 7201)
            ->assertForbidden();
    }

    public function test_upload_outside_a_user_folder_is_acknowledged_but_not_stored(): void
    {
        $this->createUser();

        $this->sendWebhook($this->uploadNotification('docnalyze/other'))
            ->assertOk()
            ->assertJsonPath('status', 'ignored');

        $this->assertCount(0, $this->em()->getRepository(File::class)->findAll());
    }

    public function test_non_upload_notifications_are_acknowledged_without_validation(): void
    {
        $this->sendWebhook(['notification_type' => 'delete', 'resources' => []])
            ->assertOk()
            ->assertJsonPath('status', 'ignored');
    }
}
