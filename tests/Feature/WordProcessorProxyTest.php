<?php

namespace Tests\Feature;

use App\Entities\File;
use App\Entities\FileAccess;
use App\Entities\FileShare;
use App\Entities\Folder;
use App\Entities\FolderAccess;
use App\Entities\FolderAccessType;
use App\Entities\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RefreshDoctrineSchema;
use Tests\TestCase;

class WordProcessorProxyTest extends TestCase
{
    use RefreshDoctrineSchema;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.word_processor.url' => 'http://word-processor.test',
            'services.cloudinary.url' => 'cloudinary://test-key:test-secret@test-cloud',
            'services.cloudinary.folder' => 'docnalyze',
        ]);
    }

    private function createUser(string $email = 'jane@example.com'): User
    {
        $user = new User('Jane', 'Doe', $email, Hash::make('secret-password'));
        $this->em()->persist($user);
        $this->em()->flush();

        return $user;
    }

    private function token(?User $user = null): string
    {
        return auth('api')->login($user ?? $this->createUser());
    }

    private function createFile(User $user, string $publicIdName = 'contract.docx', string $resourceType = 'raw', ?string $format = null, string $deliveryType = 'authenticated'): File
    {
        $file = new File($user, Str::random(32));
        $file->updateFromUpload('docnalyze/users/'.$user->getId().'/'.$publicIdName, $resourceType, $deliveryType, 'contract', $format, 1024, 1762542000, 'https://res.cloudinary.com/test-cloud/'.$publicIdName);
        $this->em()->persist($file);
        $this->em()->flush();

        return $file;
    }

    /**
     * Cloudinary serves the file's bytes; the Word Processor server converts them.
     */
    private function fakeServices(): void
    {
        Http::fake([
            'api.cloudinary.com/*' => Http::response('docx-bytes', 200),
            'http://word-processor.test/*' => Http::response(['sfdt' => 'imported'], 200),
        ]);
    }

    /**
     * @return array<string, string>
     */
    private function queryOf(string $url): array
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return $query;
    }

    public function test_proxy_requires_a_token(): void
    {
        Http::fake();

        $this->postJson('/api/word-processor/SystemClipboard', ['content' => '<p>Hi</p>'])->assertUnauthorized();
        $this->postJson('/api/word-processor/Import', ['fileId' => Str::uuid7()->toString()])->assertUnauthorized();

        Http::assertNothingSent();
    }

    public function test_import_by_file_id_fetches_the_file_server_side_and_records_the_access(): void
    {
        $this->fakeServices();
        $user = $this->createUser();
        $file = $this->createFile($user);

        $this->withToken($this->token($user))
            ->withHeader('User-Agent', 'TestBrowser/1.0')
            ->postJson('/api/word-processor/Import', ['fileId' => $file->getId()])
            ->assertOk()
            ->assertExactJson(['sfdt' => 'imported']);

        Http::assertSentInOrder([
            function (Request $request) use ($file): bool {
                $query = $this->queryOf($request->url());
                $signedParameters = Arr::except($query, ['signature', 'api_key']);
                ksort($signedParameters);

                return str_starts_with($request->url(), 'https://api.cloudinary.com/v1_1/test-cloud/raw/download?')
                    && $query['public_id'] === $file->getPublicId()
                    && $query['type'] === 'authenticated'
                    && ! isset($query['format'])
                    && (int) $query['expires_at'] <= time() + 60
                    && $query['signature'] === sha1(urldecode(http_build_query($signedParameters)).'test-secret');
            },
            function (Request $request): bool {
                $parts = collect($request->data())->keyBy('name');

                return $request->url() === 'http://word-processor.test/api/documenteditor/Import'
                    && $request->isMultipart()
                    && $parts['files']['contents'] === 'docx-bytes'
                    && $parts['files']['filename'] === 'contract.docx';
            },
        ]);

        $this->em()->clear();
        $accesses = $this->em()->getRepository(FileAccess::class)->findBy(['file' => $file->getId()]);
        $this->assertCount(1, $accesses);
        $this->assertSame($user->getId(), $accesses[0]->getUser()->getId());
        $this->assertSame('TestBrowser/1.0', $accesses[0]->getUserAgent());
        $this->assertSame('127.0.0.1', $accesses[0]->getIpAddress());
        $this->assertSame([], $this->em()->getRepository(FolderAccess::class)->findAll(), 'A file in the root folder records no folder activity.');
    }

    public function test_a_file_uploaded_before_authenticated_delivery_is_fetched_as_a_public_upload(): void
    {
        $this->fakeServices();
        $user = $this->createUser();
        $file = $this->createFile($user, deliveryType: 'upload');

        $this->withToken($this->token($user))->postJson('/api/word-processor/Import', ['fileId' => $file->getId()])->assertOk();

        Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://api.cloudinary.com/')
            && $this->queryOf($request->url())['type'] === 'upload');
    }

    public function test_a_file_shared_with_the_user_can_be_imported_and_records_folder_activity(): void
    {
        $this->fakeServices();
        $owner = $this->createUser('owner@example.com');
        $invoices = new Folder($owner, null, 'invoices');
        $year = new Folder($owner, $invoices, '2026');
        $sibling = new Folder($owner, $invoices, '2025');
        foreach ([$invoices, $year, $sibling] as $folder) {
            $this->em()->persist($folder);
        }
        $file = $this->createFile($owner);
        $file->placeIn($year);
        $viewer = $this->createUser('viewer@example.com');
        $this->em()->persist(new FileShare($file, $viewer));
        $this->em()->flush();

        $this->withToken($this->token($viewer))->postJson('/api/word-processor/Import', ['fileId' => $file->getId()])->assertOk();

        $this->em()->clear();
        $folderAccesses = $this->em()->getRepository(FolderAccess::class)->findAll();
        $folderIds = array_map(fn (FolderAccess $access): string => $access->getFolder()->getId(), $folderAccesses);
        sort($folderIds);
        $expectedFolderIds = [$invoices->getId(), $year->getId()];
        sort($expectedFolderIds);

        $this->assertSame($expectedFolderIds, $folderIds);
        foreach ($folderAccesses as $folderAccess) {
            $this->assertSame(FolderAccessType::FileAccessed, $folderAccess->getType());
            $this->assertSame($viewer->getId(), $folderAccess->getUser()->getId());
            $this->assertSame($file->getId(), $folderAccess->getFile()?->getId());
        }
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function fileIdsThatAreNotTheUsersFiles(): array
    {
        return [
            'cloud metadata URL' => ['http://169.254.169.254/latest/meta-data/'],
            'Cloudinary URL' => ['https://res.cloudinary.com/test-cloud/raw/upload/contract.docx'],
            'local path' => ['/etc/passwd'],
            'unknown file ID' => ['0199c0de-0000-7000-8000-000000000000'],
            'not a string' => [['http://169.254.169.254/']],
            'missing' => [null],
        ];
    }

    #[DataProvider('fileIdsThatAreNotTheUsersFiles')]
    public function test_a_file_id_that_is_not_one_of_the_users_files_is_refused(mixed $fileId): void
    {
        Http::fake();

        $this->withToken($this->token())
            ->postJson('/api/word-processor/Import', ['fileId' => $fileId])
            ->assertNotFound();

        Http::assertNothingSent();
    }

    public function test_another_users_file_is_refused(): void
    {
        Http::fake();
        $file = $this->createFile($this->createUser('owner@example.com'));

        $this->withToken($this->token($this->createUser('other@example.com')))
            ->postJson('/api/word-processor/Import', ['fileId' => $file->getId()])
            ->assertNotFound();

        Http::assertNothingSent();
        $this->assertSame([], $this->em()->getRepository(FileAccess::class)->findAll());
    }

    public function test_a_file_that_is_not_a_word_document_is_refused(): void
    {
        Http::fake();
        $user = $this->createUser();
        $file = $this->createFile($user, 'contract', 'image', 'pdf');

        $this->withToken($this->token($user))
            ->postJson('/api/word-processor/Import', ['fileId' => $file->getId()])
            ->assertUnprocessable();

        Http::assertNothingSent();
    }

    public function test_a_failed_download_is_a_bad_gateway_and_is_not_recorded(): void
    {
        Http::fake(['api.cloudinary.com/*' => Http::response('Not found', 404)]);
        $user = $this->createUser();
        $file = $this->createFile($user);

        $this->withToken($this->token($user))
            ->postJson('/api/word-processor/Import', ['fileId' => $file->getId()])
            ->assertStatus(502)
            ->assertJson(['message' => 'The file could not be fetched from storage.']);

        Http::assertSentCount(1);
        $this->assertSame([], $this->em()->getRepository(FileAccess::class)->findAll());
    }

    public function test_an_import_body_that_is_not_json_is_refused(): void
    {
        Http::fake();

        $this->withToken($this->token())
            ->call('POST', '/api/word-processor/Import', server: ['CONTENT_TYPE' => 'application/x-www-form-urlencoded', 'HTTP_ACCEPT' => 'application/json'], content: 'fileUrl=http://169.254.169.254/')
            ->assertStatus(415);

        Http::assertNothingSent();
    }

    public function test_proxy_forwards_json_actions(): void
    {
        Http::fake([
            'http://word-processor.test/api/documenteditor/SystemClipboard' => Http::response(['sfdt' => 'abc'], 200),
        ]);

        $this->withToken($this->token())
            ->postJson('/api/word-processor/SystemClipboard', ['content' => '<p>Hi</p>', 'type' => '.html'])
            ->assertOk()
            ->assertExactJson(['sfdt' => 'abc']);

        Http::assertSent(fn (Request $request): bool => $request->url() === 'http://word-processor.test/api/documenteditor/SystemClipboard'
            && $request->data() === ['content' => '<p>Hi</p>', 'type' => '.html']);
    }

    public function test_proxy_rebuilds_multipart_uploads_for_import(): void
    {
        Http::fake([
            'http://word-processor.test/api/documenteditor/Import' => Http::response(['sfdt' => 'imported'], 200),
        ]);

        $this->withToken($this->token())
            ->post('/api/word-processor/Import', [
                'files' => UploadedFile::fake()->createWithContent('contract.docx', 'docx-bytes'),
                'format' => 'Docx',
            ])
            ->assertOk()
            ->assertExactJson(['sfdt' => 'imported']);

        Http::assertSent(function (Request $request): bool {
            $parts = collect($request->data())->keyBy('name');

            return $request->isMultipart()
                && $parts['files']['contents'] === 'docx-bytes'
                && $parts['files']['filename'] === 'contract.docx'
                && $parts['format']['contents'] === 'Docx';
        });
    }

    public function test_actions_the_editor_does_not_need_are_refused(): void
    {
        Http::fake();
        $token = $this->token();

        foreach (['ImportFileURL', 'LoadDocument', 'Save', 'ExportSFDT', 'Export', 'SpellCheck', 'import', 'Anything'] as $action) {
            $this->withToken($token)->postJson('/api/word-processor/'.$action, ['fileUrl' => 'http://169.254.169.254/', 'FileName' => '../../etc/passwd'])->assertNotFound();
        }

        Http::assertNothingSent();
    }

    public function test_proxy_returns_bad_gateway_when_the_service_is_down(): void
    {
        Http::fake(fn () => throw new ConnectionException('Connection refused'));

        $this->withToken($this->token())
            ->postJson('/api/word-processor/SystemClipboard', [])
            ->assertStatus(502)
            ->assertJson(['message' => 'The word processor service is unavailable.']);
    }
}
