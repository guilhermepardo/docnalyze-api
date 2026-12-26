<?php

namespace Tests\Feature;

use App\Entities\File;
use App\Entities\Folder;
use App\Entities\User;
use App\Events\FileUploadProcessed;
use App\Jobs\DeleteRejectedUpload;
use App\Services\Cloudinary\CloudinaryService;
use Cloudinary\Api\Exception\RateLimited;
use Cloudinary\Cloudinary;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;
use RuntimeException;
use Tests\Concerns\RefreshDoctrineSchema;
use Tests\TestCase;

class CloudinaryUploadWebhookTest extends TestCase
{
    use RefreshDoctrineSchema;

    /**
     * Requests sent to the fake Cloudinary API (only rejected uploads are deleted through it).
     *
     * @var list<array{endpoint: string, parameters: array<string, mixed>}>
     */
    private array $cloudinaryRequests = [];

    private int $cloudinaryStatus = 200;

    private string $cloudinaryResponse = '{"result":"ok"}';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.cloudinary.url' => 'cloudinary://test-key:test-secret@test-cloud',
            'services.cloudinary.folder' => 'docnalyze',
        ]);

        $cloudinary = new Cloudinary('cloudinary://test-key:test-secret@test-cloud');
        $cloudinary->setHttpClient(new Client(['handler' => function (RequestInterface $request): Response {
            parse_str((string) $request->getBody(), $parameters);
            $this->cloudinaryRequests[] = [
                'endpoint' => Str::after($request->getUri()->getPath(), '/v1_1/test-cloud/'),
                'parameters' => $parameters,
            ];

            return new Response($this->cloudinaryStatus, ['Content-Type' => 'application/json'], $this->cloudinaryResponse);
        }]));

        $this->app->instance(CloudinaryService::class, new CloudinaryService($cloudinary, 'docnalyze'));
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
            'type' => 'authenticated',
            'format' => 'pdf',
            'bytes' => 48213,
            'original_filename' => 'contract',
            'secure_url' => 'https://res.cloudinary.com/test-cloud/image/authenticated/v1762542000/'.$folder.'/contract.pdf',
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
            ->assertJsonPath('file.upload_id', 'contract')
            ->assertJsonMissingPath('file.public_id')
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

    public function test_pdf_upload_is_stored_with_its_delivery_type(): void
    {
        $user = $this->createUser();
        $folder = 'docnalyze/users/'.$user->getId();

        $this->sendWebhook($this->uploadNotification($folder))
            ->assertCreated()
            ->assertJsonPath('file.resource_type', 'image')
            ->assertJsonMissingPath('file.secure_url');

        $file = $this->em()->getRepository(File::class)->findOneBy([]);
        $this->assertSame('authenticated', $file?->getDeliveryType());
        $this->assertSame([], $this->cloudinaryRequests);
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function outOfPolicyUploads(): array
    {
        return [
            'public delivery type' => [['type' => 'upload']],
            'image that is not a PDF' => [['format' => 'svg']],
            'raw file with a disallowed extension' => [['resource_type' => 'raw', 'format' => null, 'public_id' => 'PLACEHOLDER/page.html']],
            'Word document' => [['resource_type' => 'raw', 'format' => null, 'public_id' => 'PLACEHOLDER/notes.docx']],
            'PDF uploaded as a raw file' => [['resource_type' => 'raw', 'format' => null, 'public_id' => 'PLACEHOLDER/contract.pdf']],
            'file over the size limit' => [['bytes' => CloudinaryService::MAX_FILE_BYTES + 1]],
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    #[DataProvider('outOfPolicyUploads')]
    public function test_upload_that_breaks_the_upload_policy_is_deleted_and_not_stored(array $overrides): void
    {
        $user = $this->createUser();
        $folder = 'docnalyze/users/'.$user->getId();
        $notification = $this->uploadNotification($folder, $overrides);
        $notification['public_id'] = str_replace('PLACEHOLDER', $folder, $notification['public_id']);

        $this->sendWebhook($notification)
            ->assertOk()
            ->assertJsonPath('status', 'rejected');

        $this->assertCount(0, $this->em()->getRepository(File::class)->findAll());
        $this->assertCount(1, $this->cloudinaryRequests);
        $this->assertSame($notification['resource_type'].'/destroy', $this->cloudinaryRequests[0]['endpoint']);
        $this->assertSame($notification['public_id'], $this->cloudinaryRequests[0]['parameters']['public_id']);
        $this->assertSame($notification['type'], $this->cloudinaryRequests[0]['parameters']['type']);
    }

    public function test_rejected_upload_is_deleted_from_the_queue(): void
    {
        Queue::fake();
        $folder = 'docnalyze/users/'.$this->createUser()->getId();

        $this->sendWebhook($this->uploadNotification($folder, ['format' => 'svg']))
            ->assertOk()
            ->assertJsonPath('status', 'rejected');

        Queue::assertPushed(DeleteRejectedUpload::class, fn (DeleteRejectedUpload $job): bool => $job->publicId === $folder.'/contract'
            && $job->resourceType === 'image'
            && $job->deliveryType === 'authenticated');
        Queue::assertCount(1);
        $this->assertSame([], $this->cloudinaryRequests);
    }

    public function test_webhook_fails_without_changes_when_the_deletion_cannot_be_queued(): void
    {
        $folder = 'docnalyze/users/'.$this->createUser()->getId();
        $this->sendWebhook($this->uploadNotification($folder))->assertCreated();
        Event::fake([FileUploadProcessed::class]);
        Bus::shouldReceive('dispatch')->once()->andThrow(new RuntimeException('The queue is down.'));

        $this->sendWebhook($this->uploadNotification($folder, ['format' => 'svg']))->assertServerError();

        $this->assertCount(1, $this->em()->getRepository(File::class)->findAll());
        Event::assertNotDispatched(FileUploadProcessed::class);
    }

    public function test_deletion_job_fails_so_it_is_retried_when_cloudinary_returns_an_error(): void
    {
        $this->cloudinaryStatus = 420;
        $this->cloudinaryResponse = '{"error":{"message":"Rate limited"}}';

        $this->expectException(RateLimited::class);

        $this->app->call([new DeleteRejectedUpload('contract', 'image', 'authenticated'), 'handle']);
    }

    public function test_deletion_job_fails_so_it_is_retried_when_cloudinary_did_not_delete_the_asset(): void
    {
        $this->cloudinaryResponse = '{"result":"error"}';

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('did not delete');

        $this->app->call([new DeleteRejectedUpload('contract', 'image', 'authenticated'), 'handle']);
    }

    public function test_deletion_job_accepts_an_asset_that_is_already_gone(): void
    {
        $this->cloudinaryResponse = '{"result":"not found"}';

        $this->app->call([new DeleteRejectedUpload('contract', 'image', 'authenticated'), 'handle']);

        $this->assertCount(1, $this->cloudinaryRequests);
    }

    public function test_overwrite_that_breaks_the_upload_policy_removes_the_existing_file(): void
    {
        $user = $this->createUser();
        $folder = 'docnalyze/users/'.$user->getId();

        $this->sendWebhook($this->uploadNotification($folder))->assertCreated();
        $this->sendWebhook($this->uploadNotification($folder, ['bytes' => CloudinaryService::MAX_FILE_BYTES + 1]))
            ->assertOk()
            ->assertJsonPath('status', 'rejected');

        $this->assertCount(0, $this->em()->getRepository(File::class)->findAll());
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

    public function test_processed_upload_is_broadcast_to_its_owner_with_the_signature_public_id(): void
    {
        Event::fake([FileUploadProcessed::class]);
        $user = $this->createUser();
        $folder = 'docnalyze/users/'.$user->getId().'/invoices';

        $this->sendWebhook($this->uploadNotification($folder, ['public_id' => $folder.'/0199a1b2-report.docx']))->assertCreated();

        Event::assertDispatchedTimes(FileUploadProcessed::class, 1);
        Event::assertDispatched(function (FileUploadProcessed $event) use ($user): bool {
            $payload = $event->broadcastWith();

            return $event->broadcastOn()[0]->name === 'private-users.'.$user->getId()
                && $payload['upload_id'] === '0199a1b2-report.docx'
                && $payload['status'] === FileUploadProcessed::STATUS_PROCESSED
                && $payload['file']?->getAssetId() === '3515c6000a548515f1134043f9785c2f'
                && $payload['reason'] === null;
        });
    }

    public function test_rejected_upload_is_broadcast_to_its_owner_with_the_reason(): void
    {
        Event::fake([FileUploadProcessed::class]);
        $user = $this->createUser();
        $folder = 'docnalyze/users/'.$user->getId();

        $this->sendWebhook($this->uploadNotification($folder, ['bytes' => CloudinaryService::MAX_FILE_BYTES + 1]))
            ->assertJsonPath('status', 'rejected');

        Event::assertDispatched(function (FileUploadProcessed $event) use ($user): bool {
            $payload = $event->broadcastWith();

            return $event->broadcastOn()[0]->name === 'private-users.'.$user->getId()
                && $payload['upload_id'] === 'contract'
                && $payload['status'] === FileUploadProcessed::STATUS_REJECTED
                && $payload['file'] === null
                && is_string($payload['reason']) && $payload['reason'] !== '';
        });
    }

    public function test_ignored_notifications_are_not_broadcast(): void
    {
        Event::fake([FileUploadProcessed::class]);
        $this->createUser();

        $this->sendWebhook($this->uploadNotification('docnalyze/other'))->assertJsonPath('status', 'ignored');

        Event::assertNotDispatched(FileUploadProcessed::class);
    }

    public function test_upload_is_still_stored_when_the_websocket_server_is_unreachable(): void
    {
        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'test-key',
            'broadcasting.connections.reverb.secret' => 'test-secret',
            'broadcasting.connections.reverb.app_id' => '1',
            'broadcasting.connections.reverb.options' => ['host' => '127.0.0.1', 'port' => 1, 'scheme' => 'http', 'useTLS' => false],
        ]);
        $user = $this->createUser();

        $this->sendWebhook($this->uploadNotification('docnalyze/users/'.$user->getId()))->assertCreated();

        $this->assertCount(1, $this->em()->getRepository(File::class)->findAll());
    }
}
