<?php

namespace Tests\Feature;

use App\Entities\File;
use App\Entities\FileAccess;
use App\Entities\FileShare;
use App\Entities\User;
use App\Services\PdfViewer\PdfViewerDocuments;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Mockery;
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

    /**
     * Fake the server: Load answers like the real one (with the hashId it was given), other actions with `$answer`.
     *
     * @param  array<string, mixed>  $answer
     */
    private function fakeServer(array $answer = ['image' => '...']): void
    {
        Http::fake(fn (Request $request) => str_ends_with($request->url(), '/Load')
            ? Http::response(json_encode(['pageCount' => 3, 'hashId' => json_decode($request->body(), true)['hashId'] ?? null]), 200, ['Content-Type' => 'text/plain'])
            : Http::response($answer, 200));
    }

    /**
     * Load the file as the user and return the hashId the viewer gets back.
     *
     * @param  array<string, mixed>  $extra
     */
    private function loadDocument(User $user, File $file, array $extra = []): string
    {
        return $this->withToken($this->token($user))
            ->postJson('/api/pdfviewer/Load', ['document' => $file->getId(), 'isFileName' => 'true', ...$extra])
            ->assertOk()
            ->json('hashId');
    }

    private function documentEntry(string $hashId): mixed
    {
        return Cache::get('pdfviewer-document:'.$hashId);
    }

    private function shareFile(File $file, User $user): FileShare
    {
        $share = new FileShare($file, $user);
        $this->em()->persist($share);
        $this->em()->flush();

        return $share;
    }

    /**
     * @return list<string>
     */
    private function hashIdsLoadedOnTheServer(): array
    {
        return Http::recorded()
            ->filter(fn (array $exchange): bool => str_ends_with($exchange[0]->url(), '/Load'))
            ->map(fn (array $exchange): string => $exchange[0]->data()['hashId'])
            ->values()
            ->all();
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function documentActions(): array
    {
        return array_combine(
            ['RenderPdfPages', 'RenderPdfTexts', 'RenderThumbnailImages', 'RenderAnnotationComments', 'RenderTaggedContent', 'Bookmarks', 'Download', 'Print', 'PrintImages', 'Unload'],
            array_map(fn (string $action): array => [$action], ['RenderPdfPages', 'RenderPdfTexts', 'RenderThumbnailImages', 'RenderAnnotationComments', 'RenderTaggedContent', 'Bookmarks', 'Download', 'Print', 'PrintImages', 'Unload']),
        );
    }

    /**
     * The document actions the proxy forwards to the server: all but Unload, which it answers itself.
     *
     * @return array<string, array{0: string}>
     */
    public static function forwardedDocumentActions(): array
    {
        return array_diff_key(self::documentActions(), ['Unload' => true]);
    }

    public function test_load_swaps_the_file_id_for_a_signed_url_and_records_the_access(): void
    {
        $this->fakeServer();
        $user = $this->createUser();
        $file = $this->createFile($user);

        $hashId = $this->withToken($this->token($user))
            ->postJson('/api/pdfviewer/Load', ['document' => $file->getId(), 'isFileName' => 'true', 'zoomFactor' => '1', 'options' => (object) []])
            ->assertOk()
            ->assertJson(['pageCount' => 3])
            ->json('hashId');

        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $hashId);
        Http::assertSent(function (Request $request) use ($file, $hashId): bool {
            $body = json_decode($request->body(), true);
            parse_str((string) parse_url($body['document'], PHP_URL_QUERY), $query);

            return $request->url() === 'http://pdfviewer.test/api/PdfViewer/Load'
                && str_starts_with($body['document'], 'https://api.cloudinary.com/v1_1/test-cloud/image/download?')
                && $query['public_id'] === $file->getPublicId()
                && $query['type'] === 'authenticated'
                && $body['isFileName'] === 'true'
                && $body['zoomFactor'] === '1'
                && $body['hashId'] === $hashId
                && str_contains($request->body(), '"options":{}');
        });
        $this->assertSame(['fileId' => $file->getId(), 'userId' => null], $this->documentEntry($hashId));
        $this->assertCount(1, $this->em()->getRepository(FileAccess::class)->findBy(['file' => $file->getId(), 'user' => $user->getId()]));
    }

    public function test_a_hash_id_sent_with_load_is_ignored(): void
    {
        $this->fakeServer();
        $user = $this->createUser();
        $file = $this->createFile($user);

        $hashId = $this->withToken($this->token($user))
            ->postJson('/api/pdfviewer/Load', ['document' => $file->getId(), 'isFileName' => 'true', 'hashId' => 'someone-elses-document'])
            ->assertOk()
            ->json('hashId');

        $this->assertNotSame('someone-elses-document', $hashId);
        Http::assertSent(fn (Request $request): bool => json_decode($request->body(), true)['hashId'] === $hashId);
        $this->assertNull($this->documentEntry('someone-elses-document'));
    }

    public function test_loads_of_one_file_share_its_hash_id(): void
    {
        $this->fakeServer();
        $user = $this->createUser();
        $file = $this->createFile($user);

        $this->assertSame($this->loadDocument($user, $file), $this->loadDocument($user, $file));
        $this->assertNotSame($this->loadDocument($user, $file), $this->loadDocument($user, $this->createFile($user)));
    }

    public function test_everyone_viewing_a_file_shares_one_document_on_the_server(): void
    {
        $this->fakeServer();
        $owner = $this->createUser('owner@example.com');
        $file = $this->createFile($owner);
        $viewer = $this->createUser('viewer@example.com');
        $this->shareFile($file, $viewer);

        $ownersHashId = $this->loadDocument($owner, $file);
        $viewersHashId = $this->loadDocument($viewer, $file);

        $this->assertSame($ownersHashId, $viewersHashId);
        $this->assertSame([$ownersHashId, $ownersHashId], $this->hashIdsLoadedOnTheServer());
        $this->assertSame(['fileId' => $file->getId(), 'userId' => null], $this->documentEntry($ownersHashId));
        $this->assertSame($ownersHashId, Cache::get('pdfviewer-file:'.$file->getId()));

        foreach ([$owner, $viewer] as $user) {
            $this->withToken($this->token($user))
                ->postJson('/api/pdfviewer/RenderPdfPages', ['hashId' => $ownersHashId, 'pageNumber' => '1'])
                ->assertOk();
        }
    }

    public function test_simultaneous_first_loads_of_a_file_agree_on_one_hash_id(): void
    {
        $store = Mockery::mock(Repository::class);
        // Both Loads find no hashId; the other one claims it first, so this one's claim fails and it takes theirs.
        $store->shouldReceive('get')->with('pdfviewer-file:the-file')->twice()->andReturn(null, 'the-other-loads-hash-id');
        $store->shouldReceive('add')->once()->with('pdfviewer-file:the-file', Mockery::type('string'), 300)->andReturn(false);
        Cache::shouldReceive('store')->andReturn($store);
        config(['services.pdfviewer.document_sliding_expiration_minutes' => 5]);

        $this->assertSame('the-other-loads-hash-id', app(PdfViewerDocuments::class)->hashIdFor('the-file'));
    }

    public function test_a_load_cached_under_another_hash_id_is_refused(): void
    {
        Http::fake(['*' => Http::response(['pageCount' => 3, 'hashId' => 'md5-of-the-content'], 200)]);
        $user = $this->createUser();

        $this->withToken($this->token($user))
            ->postJson('/api/pdfviewer/Load', ['document' => $this->createFile($user)->getId(), 'isFileName' => 'true'])
            ->assertStatus(502);

        $this->assertNull($this->documentEntry('md5-of-the-content'));
    }

    public function test_a_load_the_server_refuses_is_not_remembered(): void
    {
        $stored = [];
        Http::fake(function (Request $request) use (&$stored) {
            $stored[] = json_decode($request->body(), true)['hashId'];

            return Http::response('The document is not a PDF.', 422, ['Content-Type' => 'text/plain']);
        });
        $user = $this->createUser();

        $this->withToken($this->token($user))
            ->postJson('/api/pdfviewer/Load', ['document' => $this->createFile($user)->getId(), 'isFileName' => 'true'])
            ->assertStatus(422);

        $this->assertNull($this->documentEntry($stored[0]));
        $this->assertSame([], $this->em()->getRepository(FileAccess::class)->findAll());
    }

    public function test_a_file_shared_with_the_user_can_be_loaded(): void
    {
        $this->fakeServer();
        $file = $this->createFile($this->createUser('owner@example.com'));
        $viewer = $this->createUser('viewer@example.com');
        $this->em()->persist(new FileShare($file, $viewer));
        $this->em()->flush();

        $this->loadDocument($viewer, $file);

        Http::assertSentCount(1);
    }

    #[DataProvider('forwardedDocumentActions')]
    public function test_the_loaded_document_is_forwarded_unchanged_for_the_user_who_loaded_it(string $action): void
    {
        $this->fakeServer();
        $user = $this->createUser();
        $hashId = $this->loadDocument($user, $this->createFile($user));

        $this->withToken($this->token($user))
            ->postJson('/api/pdfviewer/'.$action, ['hashId' => $hashId, 'startPage' => '0'])
            ->assertOk();

        Http::assertSent(fn (Request $request): bool => $request->url() === 'http://pdfviewer.test/api/PdfViewer/'.$action
            && $request->data() === ['hashId' => $hashId, 'startPage' => '0']);
    }

    #[DataProvider('documentActions')]
    public function test_the_hash_id_of_a_file_the_user_cannot_open_is_refused(string $action): void
    {
        $this->fakeServer();
        $owner = $this->createUser('owner@example.com');
        $hashId = $this->loadDocument($owner, $this->createFile($owner));

        $this->withToken($this->token($this->createUser('other@example.com')))
            ->postJson('/api/pdfviewer/'.$action, ['hashId' => $hashId])
            ->assertNotFound();

        Http::assertSentCount(1);
        $this->assertNotNull($this->documentEntry($hashId));
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function bodiesWithoutAKnownHashId(): array
    {
        return [
            'no hashId' => [['startPage' => '0']],
            'empty hashId' => [['hashId' => '']],
            'unknown hashId' => [['hashId' => 'abc']],
            'not a string' => [['hashId' => ['abc']]],
        ];
    }

    /**
     * @param  array<string, mixed>  $body
     */
    #[DataProvider('bodiesWithoutAKnownHashId')]
    public function test_a_request_without_a_known_hash_id_is_refused(array $body): void
    {
        Http::fake();

        $this->withToken($this->token())
            ->postJson('/api/pdfviewer/RenderPdfPages', $body)
            ->assertNotFound();

        Http::assertNothingSent();
    }

    public function test_a_hash_id_key_in_another_case_is_refused(): void
    {
        $this->fakeServer();
        $user = $this->createUser();
        $hashId = $this->loadDocument($user, $this->createFile($user));

        $this->withToken($this->token($user))
            ->postJson('/api/pdfviewer/RenderPdfPages', ['hashId' => $hashId, 'HashId' => 'another-document'])
            ->assertNotFound();

        Http::assertSentCount(1);
    }

    public function test_a_document_is_refused_on_actions_other_than_load(): void
    {
        $this->fakeServer();
        $user = $this->createUser();
        $file = $this->createFile($user);
        $hashId = $this->loadDocument($user, $file);

        $this->withToken($this->token($user))
            ->postJson('/api/pdfviewer/RenderPdfPages', ['hashId' => $hashId, 'document' => $this->createFile($user)->getId(), 'isFileName' => 'true'])
            ->assertStatus(400);

        Http::assertSentCount(1);
    }

    public function test_a_revoked_share_refuses_only_that_user_and_leaves_the_document_open(): void
    {
        $this->fakeServer();
        $owner = $this->createUser('owner@example.com');
        $file = $this->createFile($owner);
        $viewer = $this->createUser('viewer@example.com');
        $share = $this->shareFile($file, $viewer);
        $hashId = $this->loadDocument($owner, $file);
        $this->assertSame($hashId, $this->loadDocument($viewer, $file));

        $this->em()->remove($share);
        $this->em()->flush();

        $this->withToken($this->token($viewer))
            ->postJson('/api/pdfviewer/RenderPdfPages', ['hashId' => $hashId, 'pageNumber' => '1'])
            ->assertNotFound();
        $this->withToken($this->token($owner))
            ->postJson('/api/pdfviewer/RenderPdfPages', ['hashId' => $hashId, 'pageNumber' => '1'])
            ->assertOk();

        $this->assertNotNull($this->documentEntry($hashId));
        Http::assertSentCount(3);
        Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/Unload'));
    }

    public function test_unload_is_answered_without_clearing_the_shared_document(): void
    {
        $this->fakeServer();
        $owner = $this->createUser('owner@example.com');
        $file = $this->createFile($owner);
        $viewer = $this->createUser('viewer@example.com');
        $this->shareFile($file, $viewer);
        $hashId = $this->loadDocument($owner, $file);
        $this->loadDocument($viewer, $file);

        $this->withToken($this->token($owner))
            ->postJson('/api/pdfviewer/Unload', ['hashId' => $hashId, 'action' => 'Unload'])
            ->assertOk()
            ->assertHeader('Content-Type', 'text/plain; charset=utf-8')
            ->assertContent('Document cache is cleared');

        Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/Unload'));
        $this->assertNotNull($this->documentEntry($hashId));
        $this->withToken($this->token($viewer))->postJson('/api/pdfviewer/RenderPdfPages', ['hashId' => $hashId])->assertOk();
        $this->assertSame($hashId, $this->loadDocument($owner, $file));
    }

    public function test_the_document_expires_after_the_sliding_expiration_and_each_request_renews_it(): void
    {
        config(['services.pdfviewer.document_sliding_expiration_minutes' => 5]);
        $this->fakeServer();
        $user = $this->createUser();
        $file = $this->createFile($user);
        $hashId = $this->loadDocument($user, $file);

        $this->travel(4)->minutes();
        $this->withToken($this->token($user))->postJson('/api/pdfviewer/RenderPdfPages', ['hashId' => $hashId])->assertOk();

        $this->travel(4)->minutes();
        $this->withToken($this->token($user))->postJson('/api/pdfviewer/RenderPdfPages', ['hashId' => $hashId])->assertOk();
        $this->assertSame($hashId, $this->loadDocument($user, $file));

        $this->travel(6)->minutes();
        $this->withToken($this->token($user))->postJson('/api/pdfviewer/RenderPdfPages', ['hashId' => $hashId])->assertNotFound();

        $newHashId = $this->loadDocument($user, $file);
        $this->assertNotSame($hashId, $newHashId);
        $this->withToken($this->token($user))->postJson('/api/pdfviewer/RenderPdfPages', ['hashId' => $newHashId])->assertOk();
    }

    public function test_a_document_opened_with_a_password_is_the_users_own(): void
    {
        $this->fakeServer();
        $owner = $this->createUser('owner@example.com');
        $file = $this->createFile($owner);
        $viewer = $this->createUser('viewer@example.com');
        $this->shareFile($file, $viewer);

        $sharedHashId = $this->loadDocument($viewer, $file);
        $ownersHashId = $this->loadDocument($owner, $file, ['password' => 'the-password']);

        $this->assertNotSame($sharedHashId, $ownersHashId);
        $this->assertSame($ownersHashId, $this->loadDocument($owner, $file, ['password' => 'the-password']));
        $this->assertSame(['fileId' => $file->getId(), 'userId' => $owner->getId()], $this->documentEntry($ownersHashId));
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/Load')
            && $request->data()['hashId'] === $ownersHashId
            && $request->data()['password'] === 'the-password');

        $this->withToken($this->token($owner))->postJson('/api/pdfviewer/RenderPdfPages', ['hashId' => $ownersHashId])->assertOk();
        $this->withToken($this->token($viewer))->postJson('/api/pdfviewer/RenderPdfPages', ['hashId' => $ownersHashId])->assertNotFound();

        $viewersHashId = $this->loadDocument($viewer, $file, ['password' => 'the-password']);
        $this->assertNotSame($ownersHashId, $viewersHashId);
        $this->assertNotSame($sharedHashId, $viewersHashId);
        $this->assertSame($sharedHashId, $this->loadDocument($owner, $file, ['password' => '']));
    }

    public function test_a_password_key_in_another_case_is_refused(): void
    {
        Http::fake();
        $user = $this->createUser();

        $this->withToken($this->token($user))
            ->postJson('/api/pdfviewer/Load', ['document' => $this->createFile($user)->getId(), 'Password' => 'the-password'])
            ->assertNotFound();

        Http::assertNothingSent();
    }

    public function test_validate_password_gets_the_signed_url_and_no_hash_id(): void
    {
        Http::fake(['*' => Http::response(['pageCount' => 3], 200)]);
        $user = $this->createUser();
        $file = $this->createFile($user);

        $this->withToken($this->token($user))
            ->postJson('/api/pdfviewer/ValidatePassword', ['document' => $file->getId(), 'password' => 'secret', 'hashId' => 'abc'])
            ->assertOk();

        Http::assertSent(fn (Request $request): bool => str_starts_with($request->data()['document'], 'https://api.cloudinary.com/')
            && $request->data()['password'] === 'secret'
            && ! array_key_exists('hashId', $request->data()));
        $this->assertSame([], $this->em()->getRepository(FileAccess::class)->findAll());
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
        $user = $this->createUser();
        $file = $this->createFile($user);
        Http::fake(fn (Request $request) => str_ends_with($request->url(), '/Load')
            ? Http::response(['pageCount' => 3, 'hashId' => json_decode($request->body(), true)['hashId']], 200)
            : Http::response('Document not found', 400, ['Content-Type' => 'text/plain']));
        $hashId = $this->loadDocument($user, $file);

        $this->withToken($this->token($user))
            ->postJson('/api/pdfviewer/RenderPdfPages', ['hashId' => $hashId])
            ->assertStatus(400)
            ->assertContent('Document not found');
    }

    public function test_proxy_returns_bad_gateway_when_the_service_is_down(): void
    {
        $user = $this->createUser();
        $file = $this->createFile($user);
        Http::fake(fn (Request $request) => str_ends_with($request->url(), '/Load')
            ? Http::response(['pageCount' => 3, 'hashId' => json_decode($request->body(), true)['hashId']], 200)
            : throw new ConnectionException('Connection refused'));
        $hashId = $this->loadDocument($user, $file);

        $this->withToken($this->token($user))
            ->postJson('/api/pdfviewer/RenderPdfPages', ['hashId' => $hashId])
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
