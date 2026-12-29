<?php

namespace Tests\Feature;

use App\Entities\File;
use App\Entities\IngestionStatus;
use App\Entities\User;
use App\Services\Cloudinary\CloudinaryService;
use Cloudinary\Cloudinary;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RefreshDoctrineSchema;
use Tests\TestCase;

class RagFileTest extends TestCase
{
    use RefreshDoctrineSchema;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.rag.token' => 'rag-token']);
        $this->app->instance(CloudinaryService::class, new CloudinaryService(new Cloudinary('cloudinary://test-key:test-secret@test-cloud'), 'docnalyze'));
        $this->withToken('rag-token');
    }

    private function createFile(): File
    {
        $user = new User('Jane', 'Doe', Str::random(8).'@example.com', Hash::make('secret-password'));
        $file = new File($user, Str::random(32));
        $file->updateFromUpload('docnalyze/users/x/contract', 'image', 'authenticated', 'contract', 'pdf', 1024, 1762542000, 'https://res.cloudinary.com/test-cloud/contract.pdf');
        $this->em()->persist($user);
        $this->em()->persist($file);
        $this->em()->flush();

        return $file;
    }

    private function reload(File $file): File
    {
        $this->em()->clear();

        return $this->em()->find(File::class, $file->getId());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function refusedTokens(): array
    {
        return [
            'none' => ['rag-token', ''],
            'wrong' => ['rag-token', 'wrong'],
            'none, and none is set' => ['', ''],
            'any, and none is set' => ['', 'wrong'],
        ];
    }

    #[DataProvider('refusedTokens')]
    public function test_only_docnalyze_rag_gets_in(string $configured, string $sent): void
    {
        config(['services.rag.token' => $configured]);
        $file = $this->createFile();
        $this->withToken($sent);

        $this->getJson("/api/rag/files/{$file->getId()}/download-url")->assertUnauthorized();
        $this->postJson("/api/rag/files/{$file->getId()}/ingestion", ['status' => 'indexed'])->assertUnauthorized();

        $this->assertSame(IngestionStatus::Pending, $this->reload($file)->getIngestionStatus());
    }

    public function test_a_users_token_is_refused(): void
    {
        $file = $this->createFile();

        $this->withToken(auth('api')->login($file->getUser()))->getJson("/api/rag/files/{$file->getId()}/download-url")->assertUnauthorized();
    }

    public function test_the_download_link_is_signed_and_lasts_five_minutes(): void
    {
        $this->freezeSecond();
        $file = $this->createFile();

        $url = $this->getJson("/api/rag/files/{$file->getId()}/download-url")->assertOk()->json('url');

        $this->assertStringStartsWith('https://api.cloudinary.com/v1_1/test-cloud/image/download?', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame('docnalyze/users/x/contract', $query['public_id']);
        $this->assertNotEmpty($query['signature']);
        $this->assertEqualsWithDelta(time() + 300, (int) $query['expires_at'], 5);
    }

    public function test_a_deleted_file_is_gone_and_its_report_is_accepted(): void
    {
        $fileId = Str::uuid7()->toString();

        $this->getJson("/api/rag/files/{$fileId}/download-url")->assertGone();
        $this->postJson("/api/rag/files/{$fileId}/ingestion", ['status' => 'indexed'])->assertNoContent();
    }

    public function test_a_result_is_saved_for_its_file_only_and_is_not_a_change_to_it(): void
    {
        $file = $this->createFile();
        $other = $this->createFile();
        $updatedAt = $this->reload($file)->getUpdatedAt();
        $this->travel(1)->hours();

        // Reported twice, as when the first answer was lost.
        $this->postJson("/api/rag/files/{$file->getId()}/ingestion", ['status' => 'indexed'])->assertNoContent();
        $this->postJson("/api/rag/files/{$file->getId()}/ingestion", ['status' => 'indexed'])->assertNoContent();

        $file = $this->reload($file);
        $this->assertSame(IngestionStatus::Indexed, $file->getIngestionStatus());
        $this->assertEquals($updatedAt, $file->getUpdatedAt());
        $this->assertSame(IngestionStatus::Pending, $this->reload($other)->getIngestionStatus());
    }

    public function test_a_failure_keeps_its_reason_until_a_later_success(): void
    {
        $file = $this->createFile();

        $this->postJson("/api/rag/files/{$file->getId()}/ingestion", ['status' => 'failed', 'error' => str_repeat('é', 300)])->assertNoContent();
        $failed = $this->reload($file);
        $this->assertSame(IngestionStatus::Failed, $failed->getIngestionStatus());
        $this->assertSame(str_repeat('é', 255), $failed->getIngestionError());

        $this->postJson("/api/rag/files/{$file->getId()}/ingestion", ['status' => 'no_text', 'error' => null])->assertNoContent();
        $done = $this->reload($file);
        $this->assertSame(IngestionStatus::NoText, $done->getIngestionStatus());
        $this->assertNull($done->getIngestionError());
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalidReports(): array
    {
        return [
            'no status' => [[], 'status'],
            'unknown status' => [['status' => 'done'], 'status'],
            'not an ending' => [['status' => 'pending'], 'status'],
            'failed without a reason' => [['status' => 'failed'], 'error'],
        ];
    }

    /**
     * @param  array<string, mixed>  $report
     */
    #[DataProvider('invalidReports')]
    public function test_an_invalid_report_is_refused(array $report, string $field): void
    {
        $file = $this->createFile();

        $this->postJson("/api/rag/files/{$file->getId()}/ingestion", $report)->assertUnprocessable()->assertJsonValidationErrors($field);

        $this->assertSame(IngestionStatus::Pending, $this->reload($file)->getIngestionStatus());
    }
}
