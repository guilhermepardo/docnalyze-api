<?php

namespace Tests\Feature;

use App\Entities\File;
use App\Entities\FileAccess;
use App\Entities\FileShare;
use App\Entities\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RefreshDoctrineSchema;
use Tests\TestCase;

class PdfViewerProxyTest extends TestCase
{
    use RefreshDoctrineSchema;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.pdfviewer.url' => 'http://pdfviewer.test',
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

    private function createFile(User $user): File
    {
        $file = new File($user, Str::random(32));
        $file->updateFromUpload('docnalyze/users/'.$user->getId().'/contract', 'image', 'authenticated', 'contract', 'pdf', 1024, 1762542000, 'https://res.cloudinary.com/test-cloud/contract.pdf');
        $this->em()->persist($file);
        $this->em()->flush();

        return $file;
    }

    public function test_proxy_requires_a_token(): void
    {
        Http::fake();

        $this->postJson('/api/pdfviewer/Load', ['document' => 'contract.pdf'])->assertUnauthorized();

        Http::assertNothingSent();
    }

    public function test_load_swaps_the_file_id_for_a_signed_url_and_records_the_access(): void
    {
        Http::fake([
            'http://pdfviewer.test/api/PdfViewer/Load' => Http::response(['pageCount' => 3], 200),
        ]);
        $user = $this->createUser();
        $file = $this->createFile($user);

        $this->withToken($this->token($user))
            ->postJson('/api/pdfviewer/Load', ['document' => $file->getId(), 'isFileName' => 'true', 'zoomFactor' => '1', 'options' => (object) []])
            ->assertOk()
            ->assertExactJson(['pageCount' => 3]);

        Http::assertSent(function (Request $request) use ($file): bool {
            $body = json_decode($request->body(), true);
            parse_str((string) parse_url($body['document'], PHP_URL_QUERY), $query);

            return $request->url() === 'http://pdfviewer.test/api/PdfViewer/Load'
                && str_starts_with($body['document'], 'https://api.cloudinary.com/v1_1/test-cloud/image/download?')
                && $query['public_id'] === $file->getPublicId()
                && $query['type'] === 'authenticated'
                && $body['isFileName'] === 'true'
                && $body['zoomFactor'] === '1'
                && str_contains($request->body(), '"options":{}');
        });
        $this->assertCount(1, $this->em()->getRepository(FileAccess::class)->findBy(['file' => $file->getId(), 'user' => $user->getId()]));
    }

    public function test_a_file_shared_with_the_user_can_be_loaded(): void
    {
        Http::fake(['*' => Http::response(['pageCount' => 3], 200)]);
        $file = $this->createFile($this->createUser('owner@example.com'));
        $viewer = $this->createUser('viewer@example.com');
        $this->em()->persist(new FileShare($file, $viewer));
        $this->em()->flush();

        $this->withToken($this->token($viewer))
            ->postJson('/api/pdfviewer/Load', ['document' => $file->getId(), 'isFileName' => 'true'])
            ->assertOk();

        Http::assertSentCount(1);
    }

    public function test_other_actions_get_the_signed_url_without_recording_an_access(): void
    {
        Http::fake(['*' => Http::response(['image' => '...'], 200)]);
        $user = $this->createUser();
        $file = $this->createFile($user);

        $this->withToken($this->token($user))
            ->postJson('/api/pdfviewer/RenderPdfPages', ['document' => $file->getId(), 'hashId' => 'abc', 'pageNumber' => '0'])
            ->assertOk();

        Http::assertSent(fn (Request $request): bool => str_starts_with(json_decode($request->body(), true)['document'], 'https://api.cloudinary.com/')
            && json_decode($request->body(), true)['hashId'] === 'abc');
        $this->assertSame([], $this->em()->getRepository(FileAccess::class)->findAll());
    }

    public function test_requests_without_a_document_are_forwarded_unchanged(): void
    {
        Http::fake(['*' => Http::response(['image' => '...'], 200)]);

        $this->withToken($this->token())
            ->postJson('/api/pdfviewer/RenderThumbnailImages', ['hashId' => 'abc', 'startPage' => '0'])
            ->assertOk();

        Http::assertSent(fn (Request $request): bool => $request->data() === ['hashId' => 'abc', 'startPage' => '0']);
    }

    public function test_bookmarks_are_forwarded(): void
    {
        Http::fake(['http://pdfviewer.test/api/PdfViewer/Bookmarks' => Http::response(['bookmarks' => []], 200)]);

        $this->withToken($this->token())
            ->postJson('/api/pdfviewer/Bookmarks', ['hashId' => 'abc'])
            ->assertOk()
            ->assertJson(['bookmarks' => []]);

        Http::assertSent(fn (Request $request): bool => $request->url() === 'http://pdfviewer.test/api/PdfViewer/Bookmarks'
            && $request->data() === ['hashId' => 'abc']);
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function documentsThatAreNotTheUsersFiles(): array
    {
        return [
            'cloud metadata URL' => ['http://169.254.169.254/latest/meta-data/'],
            'internal service URL' => ['http://mysql:3306/'],
            'Cloudinary URL' => ['https://res.cloudinary.com/test-cloud/image/upload/contract.pdf'],
            'local path' => ['/etc/passwd'],
            'file name' => ['contract.pdf'],
            'unknown file ID' => ['0199c0de-0000-7000-8000-000000000000'],
            'not a string' => [['http://169.254.169.254/']],
        ];
    }

    #[DataProvider('documentsThatAreNotTheUsersFiles')]
    public function test_a_document_that_is_not_one_of_the_users_files_is_refused(mixed $document): void
    {
        Http::fake();

        $this->withToken($this->token())
            ->postJson('/api/pdfviewer/Load', ['document' => $document, 'isFileName' => 'true'])
            ->assertNotFound();

        Http::assertNothingSent();
    }

    public function test_another_users_file_is_refused(): void
    {
        Http::fake();
        $file = $this->createFile($this->createUser('owner@example.com'));

        $this->withToken($this->token($this->createUser('other@example.com')))
            ->postJson('/api/pdfviewer/Load', ['document' => $file->getId(), 'isFileName' => 'true'])
            ->assertNotFound();

        Http::assertNothingSent();
        $this->assertSame([], $this->em()->getRepository(FileAccess::class)->findAll());
    }

    public function test_a_document_key_in_another_case_is_refused(): void
    {
        Http::fake();
        $user = $this->createUser();
        $file = $this->createFile($user);

        $this->withToken($this->token($user))
            ->postJson('/api/pdfviewer/Load', ['document' => $file->getId(), 'Document' => 'http://169.254.169.254/'])
            ->assertNotFound();

        Http::assertNothingSent();
    }

    public function test_a_body_that_is_not_a_json_object_is_refused(): void
    {
        Http::fake();

        $this->withToken($this->token())
            ->call('POST', '/api/pdfviewer/Load', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], content: 'document=http://169.254.169.254/')
            ->assertStatus(400);

        Http::assertNothingSent();
    }

    public function test_actions_the_viewer_does_not_need_are_refused(): void
    {
        Http::fake();
        $token = $this->token();

        foreach (['ImportAnnotations', 'ExportFormFields', 'ImportFormFields', 'ExportAnnotations', 'Anything'] as $action) {
            $this->withToken($token)->postJson('/api/pdfviewer/'.$action, ['fileName' => '/etc/passwd'])->assertNotFound();
        }

        Http::assertNothingSent();
    }

    public function test_file_uploads_are_refused(): void
    {
        Http::fake();

        $this->withToken($this->token())
            ->post('/api/pdfviewer/Load', ['document' => 'http://169.254.169.254/', 'file' => UploadedFile::fake()->create('a.pdf')], ['Accept' => 'application/json'])
            ->assertStatus(415);

        Http::assertNothingSent();
    }

    public function test_proxy_passes_through_upstream_errors(): void
    {
        Http::fake(['*' => Http::response('Document not found', 400, ['Content-Type' => 'text/plain'])]);

        $this->withToken($this->token())
            ->postJson('/api/pdfviewer/RenderPdfPages', ['hashId' => 'missing'])
            ->assertStatus(400)
            ->assertContent('Document not found');
    }

    public function test_proxy_returns_bad_gateway_when_the_service_is_down(): void
    {
        Http::fake(fn () => throw new ConnectionException('Connection refused'));

        $this->withToken($this->token())
            ->postJson('/api/pdfviewer/Unload', ['hashId' => 'abc'])
            ->assertStatus(502)
            ->assertJson(['message' => 'The PDF viewer service is unavailable.']);
    }

    public function test_proxy_rejects_actions_that_are_not_a_single_word(): void
    {
        Http::fake();

        $this->withToken($this->token())
            ->postJson('/api/pdfviewer/..%2Fother', [])
            ->assertNotFound();

        Http::assertNothingSent();
    }
}
