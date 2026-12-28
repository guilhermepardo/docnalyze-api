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
use Illuminate\Contracts\Queue\Job;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery;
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

    private function runJob(IngestFile $job): void
    {
        $this->app->call([$job, 'handle']);
    }

    public function test_an_upload_and_each_new_version_are_queued_but_a_redelivery_of_an_indexed_one_is_not(): void
    {
        $user = $this->createUser();

        $this->sendWebhook($user)->assertCreated();
        Queue::assertPushed(IngestFile::class, fn (IngestFile $job): bool => $job->version === self::VERSION && $job->connection === 'ingestion');

        $file = $this->em()->getRepository(File::class)->findOneBy(['assetId' => 'asset-1']);
        Http::fake(['rag.test/*' => Http::response(['status' => 'indexed', 'chunks' => 3])]);
        $this->runJob(new IngestFile($file->getId(), self::VERSION));
        $this->em()->clear();

        $this->sendWebhook($user)->assertOk();
        Queue::assertPushedTimes(IngestFile::class, 1);

        $this->sendWebhook($user, self::VERSION + 1)->assertOk();
        Queue::assertPushedTimes(IngestFile::class, 2);
        $this->assertSame(IngestionStatus::Pending, $this->reload($file)->getIngestionStatus());
    }

    public function test_nothing_is_queued_without_the_service_address(): void
    {
        config(['services.rag.url' => '']);
        $user = $this->createUser();

        $this->sendWebhook($user)->assertCreated();

        Queue::assertNothingPushed();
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

    #[DataProvider('results')]
    public function test_the_result_is_saved(int $httpStatus, array $body, IngestionStatus $status, ?string $error): void
    {
        $file = $this->createFile();
        Http::fake(['rag.test/*' => Http::response($body, $httpStatus)]);

        $this->runJob(new IngestFile($file->getId(), self::VERSION));

        Http::assertSent(fn (Request $request): bool => $request->url() === 'http://rag.test/ingest'
            && $request->hasHeader('Authorization', 'Bearer rag-token')
            && $request['file_id'] === $file->getId()
            && $request['version'] === self::VERSION
            && str_starts_with($request['url'], 'https://api.cloudinary.com/'));
        $file = $this->reload($file);
        $this->assertSame($status, $file->getIngestionStatus());
        $this->assertSame($error, $file->getIngestionError());
    }

    /**
     * @return array<string, array{int, array<string, mixed>, IngestionStatus, ?string}>
     */
    public static function results(): array
    {
        return [
            'indexed' => [200, ['status' => 'indexed', 'chunks' => 3], IngestionStatus::Indexed, null],
            'no text' => [200, ['status' => 'no_text', 'chunks' => 0], IngestionStatus::NoText, null],
            'rejected' => [422, ['message' => 'The PDF could not be read.'], IngestionStatus::Failed, 'The PDF could not be read.'],
            'outdated' => [409, ['message' => 'Newer.'], IngestionStatus::Pending, null],
        ];
    }

    public function test_a_used_up_quota_releases_the_job_until_it_resets(): void
    {
        $file = $this->createFile();
        Http::fake(['rag.test/*' => Http::response(['message' => 'Used up.'], 503, ['Retry-After' => '3600'])]);
        $queueJob = Mockery::mock(Job::class);
        $queueJob->shouldReceive('release')->once()->with(3600);

        $this->runJob((new IngestFile($file->getId(), self::VERSION))->setJob($queueJob));

        $this->assertSame(IngestionStatus::Pending, $this->reload($file)->getIngestionStatus());
    }

    #[DataProvider('errors')]
    public function test_other_errors_are_thrown_to_be_retried(int $httpStatus, array $body): void
    {
        $file = $this->createFile();
        Http::fake(['rag.test/*' => Http::response($body, $httpStatus)]);

        $this->expectException(RuntimeException::class);

        $this->runJob(new IngestFile($file->getId(), self::VERSION));
    }

    /**
     * @return array<string, array{int, array<string, mixed>}>
     */
    public static function errors(): array
    {
        return [
            'unavailable' => [503, ['message' => 'Unavailable.']],
            'wrong token' => [401, ['detail' => 'Unauthenticated.']],
            'a request it does not understand' => [422, ['detail' => [['msg' => 'Field required']]]],
        ];
    }

    public function test_a_job_that_gives_up_marks_only_its_own_version_as_failed(): void
    {
        $file = $this->createFile();

        (new IngestFile($file->getId(), self::VERSION - 1))->failed(null);
        $this->assertSame(IngestionStatus::Pending, $this->reload($file)->getIngestionStatus());

        (new IngestFile($file->getId(), self::VERSION))->failed(null);
        $this->assertSame(IngestionStatus::Failed, $this->reload($file)->getIngestionStatus());
    }

    public function test_deleted_outdated_and_already_indexed_files_are_not_sent(): void
    {
        $file = $this->createFile();
        Http::fake(['rag.test/*' => Http::response(['status' => 'indexed', 'chunks' => 1])]);

        $this->runJob(new IngestFile((string) Str::uuid7(), self::VERSION));
        $this->runJob(new IngestFile($file->getId(), self::VERSION - 1));
        Http::assertNothingSent();

        $this->runJob(new IngestFile($file->getId(), self::VERSION));
        $this->runJob(new IngestFile($file->getId(), self::VERSION));
        Http::assertSentCount(1);
    }

    public function test_the_delete_job_calls_the_service_and_throws_when_it_fails(): void
    {
        $id = (string) Str::uuid7();
        Http::fakeSequence('rag.test/*')->push('', 204)->push('', 503);

        $this->app->call([new DeleteFileChunks($id), 'handle']);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE' && $request->url() === 'http://rag.test/files/'.$id);

        $this->expectException(RuntimeException::class);
        $this->app->call([new DeleteFileChunks($id), 'handle']);
    }

    public function test_the_command_queues_pending_and_failed_files_and_all_of_them_on_request(): void
    {
        $user = $this->createUser();
        $this->createFile($user);
        $failed = $this->createFile($user);
        $indexed = $this->createFile($user);
        (new IngestFile($failed->getId(), self::VERSION))->failed(null);
        Http::fake(['rag.test/*' => Http::response(['status' => 'indexed', 'chunks' => 1])]);
        $this->runJob(new IngestFile($indexed->getId(), self::VERSION));

        $this->artisan('files:ingest')->expectsOutput('2 files queued.')->assertSuccessful();
        Queue::assertPushedTimes(IngestFile::class, 2);

        $this->artisan('files:ingest --all')->expectsOutput('3 files queued.')->assertSuccessful();
        Queue::assertPushedTimes(IngestFile::class, 5);
    }

    public function test_the_scheduled_check_queues_only_lost_and_unavailable_files(): void
    {
        $user = $this->createUser();
        $lost = $this->createFile($user);
        $unavailable = $this->createFile($user);
        $damaged = $this->createFile($user);
        $indexed = $this->createFile($user);
        $old = $this->createFile($user);
        (new IngestFile($unavailable->getId(), self::VERSION))->failed(null);
        Http::fakeSequence('rag.test/*')->push(['message' => 'The PDF could not be read.'], 422)->push(['status' => 'indexed', 'chunks' => 1]);
        $this->runJob(new IngestFile($damaged->getId(), self::VERSION));
        $this->runJob(new IngestFile($indexed->getId(), self::VERSION));
        $this->em()->createQuery('UPDATE '.File::class.' file SET file.updatedAt = :date WHERE file.id = :id')
            ->execute(['date' => now()->subDays(8)->toDateTimeString(), 'id' => $old->getId()]);
        $this->em()->clear();

        $this->artisan('files:requeue')->expectsOutput('2 files queued again.')->assertSuccessful();

        $queued = Queue::pushed(IngestFile::class)->map(fn (IngestFile $job): string => $job->fileId)->all();
        $this->assertEqualsCanonicalizing([$lost->getId(), $unavailable->getId()], $queued);
        $this->assertSame(IngestionStatus::Pending, $this->reload($unavailable)->getIngestionStatus());
        $this->assertSame(IngestionStatus::Failed, $this->reload($damaged)->getIngestionStatus());

        // Their jobs are now in the queue.
        $this->artisan('files:requeue')->expectsOutput('0 files queued again.')->assertSuccessful();
        Queue::assertPushedTimes(IngestFile::class, 2);
    }

    public function test_the_scheduled_check_queues_a_new_version_when_only_an_older_one_is_in_the_queue(): void
    {
        $file = $this->createFile(version: self::VERSION + 1);
        Queue::connection('ingestion')->push(new IngestFile($file->getId(), self::VERSION));

        $this->artisan('files:requeue')->expectsOutput('1 files queued again.')->assertSuccessful();
    }

    public function test_the_scheduled_check_does_nothing_without_the_service_address(): void
    {
        config(['services.rag.url' => '']);
        $this->createFile();

        $this->artisan('files:requeue')->assertSuccessful();

        Queue::assertNothingPushed();
    }
}
