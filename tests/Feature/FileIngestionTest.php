<?php

namespace Tests\Feature;

use App\Entities\File;
use App\Entities\IngestionStatus;
use App\Entities\User;
use App\Jobs\DeleteFileChunks;
use App\Jobs\IngestFile;
use App\Services\Cloudinary\CloudinaryService;
use Cloudinary\Cloudinary;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\RefreshDoctrineSchema;
use Tests\TestCase;

class FileIngestionTest extends TestCase
{
    use RefreshDoctrineSchema;

    private const int VERSION = 1762542000;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.rag.url' => 'http://rag.test', 'services.rag.token' => 'rag-token', 'services.cloudinary.folder' => 'docnalyze']);

        $cloudinary = new Cloudinary('cloudinary://test-key:test-secret@test-cloud');
        $cloudinary->setHttpClient(new GuzzleClient(['handler' => fn (): PsrResponse => new PsrResponse(200, ['Content-Type' => 'application/json'], '{"result":"ok"}')]));
        $this->app->instance(CloudinaryService::class, new CloudinaryService($cloudinary, 'docnalyze'));

        Http::preventStrayRequests();
        Queue::fake();
    }

    private function createUser(): User
    {
        $user = new User('Jane', 'Doe', 'jane@example.com', Hash::make('secret-password'));
        $this->em()->persist($user);
        $this->em()->flush();

        return $user;
    }

    private function createFile(?User $user = null, int $version = self::VERSION): File
    {
        $file = new File($user ?? $this->createUser(), Str::random(32));
        $this->upload($file, $version);
        $this->em()->persist($file);
        $this->em()->flush();

        return $file;
    }

    private function upload(File $file, int $version): void
    {
        $file->updateFromUpload('docnalyze/users/x/contract', 'image', 'authenticated', 'contract', 'pdf', 1024, $version, 'https://res.cloudinary.com/test-cloud/contract.pdf');
    }

    private function reload(File $file): File
    {
        $this->em()->clear();

        return $this->em()->find(File::class, $file->getId());
    }

    private function sendWebhook(User $user, int $version = self::VERSION, int $bytes = 1024): TestResponse
    {
        $folder = 'docnalyze/users/'.$user->getId();
        $body = json_encode([
            'notification_type' => 'upload', 'asset_id' => 'asset-1', 'public_id' => $folder.'/contract', 'version' => $version,
            'resource_type' => 'image', 'type' => 'authenticated', 'format' => 'pdf', 'bytes' => $bytes,
            'original_filename' => 'contract', 'secure_url' => 'https://res.cloudinary.com/test-cloud/contract.pdf',
        ], JSON_THROW_ON_ERROR);

        return $this->call('POST', '/api/upload', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_CLD_TIMESTAMP' => (string) time(),
            'HTTP_X_CLD_SIGNATURE' => sha1($body.time().'test-secret'),
        ], content: $body);
    }

    private function setStatus(File $file, IngestionStatus $status, ?string $error = null): void
    {
        $this->em()->createQuery('UPDATE '.File::class.' file SET file.ingestionStatus = :status, file.ingestionError = :error WHERE file.id = :id')
            ->execute(['status' => $status->value, 'error' => $error, 'id' => $file->getId()]);
    }

    /**
     * docnalyze-rag, with chunks of these files.
     *
     * @param  list<string>  $indexed
     */
    private function fakeRag(array $indexed = []): void
    {
        Http::fake([
            'rag.test/ingest' => Http::response(['queued' => 1], 202),
            'rag.test/files' => Http::response(['file_ids' => $indexed]),
            'rag.test/files/*' => Http::response('', 204),
        ]);
    }

    /**
     * @return list<string>
     */
    private function sentFileIds(): array
    {
        return Http::recorded(fn (Request $request): bool => $request->url() === 'http://rag.test/ingest')
            ->flatMap(fn (array $call): array => $call[0]['file_ids'])->all();
    }

    /**
     * @return list<string>
     */
    private function deletedFileIds(): array
    {
        return Http::recorded(fn (Request $request): bool => $request->method() === 'DELETE')
            ->map(fn (array $call): string => basename($call[0]->url()))->values()->all();
    }

    public function test_an_upload_is_queued_but_a_redelivery_of_an_indexed_one_is_not(): void
    {
        $user = $this->createUser();

        $this->sendWebhook($user)->assertCreated();
        $file = $this->em()->getRepository(File::class)->findOneBy(['assetId' => 'asset-1']);
        Queue::assertPushed(IngestFile::class, fn (IngestFile $job): bool => $job->fileId === $file->getId() && $job->connection === null);

        $this->setStatus($file, IngestionStatus::Indexed);
        $this->em()->clear();
        $this->sendWebhook($user)->assertOk();

        Queue::assertPushedTimes(IngestFile::class, 1);
    }

    public function test_nothing_is_queued_or_sent_without_the_service_address(): void
    {
        config(['services.rag.url' => '']);
        $user = $this->createUser();

        $this->sendWebhook($user)->assertCreated();
        $this->artisan('files:sync')->assertSuccessful();
        $this->artisan('files:ingest')->assertFailed();

        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_an_upload_is_saved_when_the_queue_is_down(): void
    {
        Queue::shouldReceive('connection')->andThrow(new RuntimeException('Connection refused'));

        $this->sendWebhook($this->createUser())->assertCreated();

        $file = $this->em()->getRepository(File::class)->findOneBy(['assetId' => 'asset-1']);
        $this->assertSame(IngestionStatus::Pending, $file->getIngestionStatus());
    }

    public function test_deleted_and_rejected_files_have_their_chunks_deleted(): void
    {
        $user = $this->createUser();
        $deleted = $this->createFile($user)->getId();
        $this->withToken(auth('api')->login($user))->deleteJson('/api/files/'.$deleted)->assertNoContent();
        Queue::assertPushed(DeleteFileChunks::class, fn (DeleteFileChunks $job): bool => $job->fileId === $deleted);

        $this->sendWebhook($user)->assertCreated();
        $rejected = $this->em()->getRepository(File::class)->findOneBy(['assetId' => 'asset-1'])->getId();
        $this->sendWebhook($user, self::VERSION + 1, CloudinaryService::MAX_FILE_BYTES + 1)->assertJsonPath('status', 'rejected');
        Queue::assertPushed(DeleteFileChunks::class, fn (DeleteFileChunks $job): bool => $job->fileId === $rejected);
    }

    public function test_the_jobs_call_the_service(): void
    {
        $this->fakeRag();

        $this->app->call([new IngestFile('file-1'), 'handle']);
        $this->app->call([new DeleteFileChunks('file-2'), 'handle']);

        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer rag-token'));
        $this->assertSame(['file-1'], $this->sentFileIds());
        $this->assertSame(['file-2'], $this->deletedFileIds());
    }

    #[DataProvider('jobs')]
    public function test_a_job_fails_when_the_service_refuses(string $job): void
    {
        Http::fake(['rag.test/*' => Http::response(['message' => 'The queue is unavailable.'], 503)]);

        $this->expectException(RequestException::class);

        $this->app->call([new $job('file-1'), 'handle']);
    }

    /**
     * @return array<string, array{class-string}>
     */
    public static function jobs(): array
    {
        return ['ingest' => [IngestFile::class], 'delete' => [DeleteFileChunks::class]];
    }

    public function test_the_sync_sends_pending_files_and_deletes_chunks_of_files_that_are_gone(): void
    {
        $user = $this->createUser();
        $pending = $this->createFile($user);
        $indexed = $this->createFile($user);
        $failed = $this->createFile($user);
        $this->setStatus($indexed, IngestionStatus::Indexed);
        $this->setStatus($failed, IngestionStatus::Failed, 'Damaged.');
        $gone = (string) Str::uuid7();
        $this->fakeRag([$indexed->getId(), $gone, $pending->getId()]);

        $this->artisan('files:sync')->expectsOutput('1 pending files sent, chunks of 1 deleted files removed.')->assertSuccessful();

        $this->assertSame([$pending->getId()], $this->sentFileIds());
        $this->assertSame([$gone], $this->deletedFileIds());
        $this->assertSame(IngestionStatus::Failed, $this->reload($failed)->getIngestionStatus());
    }

    public function test_a_file_uploaded_during_the_sync_keeps_its_chunks(): void
    {
        $user = $this->createUser();
        $new = null;
        Http::fake([
            'rag.test/ingest' => Http::response(['queued' => 1], 202),
            'rag.test/files' => function () use ($user, &$new) {
                $new = $this->createFile($user);

                return Http::response(['file_ids' => [$new->getId()]]);
            },
        ]);

        $this->artisan('files:sync')->assertSuccessful();

        $this->assertSame([$new->getId()], $this->sentFileIds());
        $this->assertSame([], $this->deletedFileIds());
    }

    public function test_the_sync_changes_nothing_while_the_service_is_down(): void
    {
        $file = $this->createFile();
        Http::fake(['rag.test/*' => Http::response(['message' => 'The database is unavailable.'], 503)]);

        $this->artisan('files:sync')->assertFailed();

        Http::assertSentCount(1);
        $this->assertSame(IngestionStatus::Pending, $this->reload($file)->getIngestionStatus());
    }

    public function test_the_sync_runs_every_five_minutes(): void
    {
        $event = collect($this->app->make(Schedule::class)->events())->first(fn ($event): bool => str_contains((string) $event->command, 'files:sync'));

        $this->assertSame('*/5 * * * *', $event?->expression);
    }

    public function test_the_command_sends_failed_files_again_and_all_of_them_on_request(): void
    {
        $user = $this->createUser();
        $failed = $this->createFile($user);
        $indexed = $this->createFile($user);
        $this->setStatus($failed, IngestionStatus::Failed, 'Gave up.');
        $this->setStatus($indexed, IngestionStatus::Indexed);
        $this->fakeRag();

        $this->artisan('files:ingest')->assertSuccessful();
        $this->assertSame([$failed->getId()], $this->sentFileIds());
        $this->assertNull($this->reload($failed)->getIngestionError());
        $this->assertSame(IngestionStatus::Indexed, $this->reload($indexed)->getIngestionStatus());

        $this->artisan('files:ingest --all')->assertSuccessful();
        $this->assertEqualsCanonicalizing([$failed->getId(), $failed->getId(), $indexed->getId()], $this->sentFileIds());
    }
}
