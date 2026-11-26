<?php

namespace Tests\Feature;

use App\Entities\File;
use App\Entities\FileAccess;
use App\Entities\FileShare;
use App\Entities\User;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RefreshDoctrineSchema;
use Tests\TestCase;

class SpreadsheetProxyTest extends TestCase
{
    use RefreshDoctrineSchema;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.spreadsheet.url' => 'http://spreadsheet.test',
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

    private function createFile(User $user, string $publicIdName = 'budget.xlsx'): File
    {
        $file = new File($user, Str::random(32));
        $file->updateFromUpload('docnalyze/users/'.$user->getId().'/'.$publicIdName, 'raw', 'authenticated', 'budget', null, 1024, 1762542000, 'https://res.cloudinary.com/test-cloud/'.$publicIdName);
        $this->em()->persist($file);
        $this->em()->flush();

        return $file;
    }

    /**
     * @param  array<string, string>  $fields
     */
    private function postSaveForm(array $fields, ?string $token = null): TestResponse
    {
        return $this->call('POST', '/api/spreadsheet/save', $fields, [], [], [
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer '.($token ?? $this->token()),
        ], http_build_query($fields));
    }

    public function test_proxy_requires_a_token(): void
    {
        Http::fake();

        $this->postJson('/api/spreadsheet/open', ['fileId' => Str::uuid7()->toString()])->assertUnauthorized();
        $this->post('/api/spreadsheet/save', ['JSONData' => '{}'], ['Accept' => 'application/json'])->assertUnauthorized();

        Http::assertNothingSent();
    }

    public function test_open_by_file_id_fetches_the_file_server_side_and_records_the_access(): void
    {
        Http::fake([
            'api.cloudinary.com/*' => Http::response('xlsx-bytes', 200),
            'http://spreadsheet.test/api/spreadsheet/open' => Http::response(['Workbook' => ['sheets' => []]], 200),
        ]);
        $owner = $this->createUser('owner@example.com');
        $file = $this->createFile($owner);
        $viewer = $this->createUser('viewer@example.com');
        $this->em()->persist(new FileShare($file, $viewer));
        $this->em()->flush();

        $this->withToken($this->token($viewer))
            ->postJson('/api/spreadsheet/open', ['fileId' => $file->getId()])
            ->assertOk()
            ->assertExactJson(['Workbook' => ['sheets' => []]]);

        Http::assertSentInOrder([
            fn (Request $request): bool => str_starts_with($request->url(), 'https://api.cloudinary.com/v1_1/test-cloud/raw/download?'),
            fn (Request $request): bool => $request->url() === 'http://spreadsheet.test/api/spreadsheet/open'
                && $request->isMultipart()
                && $request->data()[0]['name'] === 'file'
                && $request->data()[0]['contents'] === 'xlsx-bytes'
                && $request->data()[0]['filename'] === 'budget.xlsx',
        ]);
        $this->assertCount(1, $this->em()->getRepository(FileAccess::class)->findBy(['file' => $file->getId(), 'user' => $viewer->getId()]));
    }

    public function test_another_users_file_is_refused(): void
    {
        Http::fake();
        $file = $this->createFile($this->createUser('owner@example.com'));

        foreach ([$file->getId(), 'http://169.254.169.254/', '/etc/passwd', null] as $fileId) {
            $this->withToken($this->token($this->createUser(Str::random(8).'@example.com')))
                ->postJson('/api/spreadsheet/open', ['fileId' => $fileId])
                ->assertNotFound();
        }

        Http::assertNothingSent();
        $this->assertSame([], $this->em()->getRepository(FileAccess::class)->findAll());
    }

    public function test_a_file_that_is_not_a_spreadsheet_is_refused(): void
    {
        Http::fake();
        $user = $this->createUser();
        $file = $this->createFile($user, 'contract.docx');

        $this->withToken($this->token($user))
            ->postJson('/api/spreadsheet/open', ['fileId' => $file->getId()])
            ->assertUnprocessable();

        Http::assertNothingSent();
    }

    public function test_proxy_forwards_workbooks_uploaded_from_the_users_computer(): void
    {
        Http::fake([
            'http://spreadsheet.test/api/spreadsheet/open' => Http::response(['Workbook' => ['sheets' => []]], 200),
        ]);

        $this->withToken($this->token())
            ->post('/api/spreadsheet/open', ['files' => UploadedFile::fake()->createWithContent('book.csv', "a,b\n1,2\n")])
            ->assertOk()
            ->assertExactJson(['Workbook' => ['sheets' => []]]);

        Http::assertSent(fn (Request $request): bool => $request->isMultipart()
            && $request->data()[0]['name'] === 'files'
            && $request->data()[0]['contents'] === "a,b\n1,2\n");
    }

    public function test_save_forwards_only_the_conversion_fields_and_returns_the_download(): void
    {
        Http::fake([
            'http://spreadsheet.test/api/spreadsheet/save' => Http::response('xlsx-bytes', 200, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => 'attachment; filename=Book.xlsx',
            ]),
        ]);

        $this->postSaveForm(['JSONData' => '{"sheets":[]}', 'fileName' => 'Book', 'saveType' => 'Xlsx', 'pdfLayoutSettings' => '{}', 'filePath' => '/app/wwwroot/Book.xlsx'])
            ->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename=Book.xlsx')
            ->assertContent('xlsx-bytes');

        Http::assertSent(fn (Request $request): bool => $request->url() === 'http://spreadsheet.test/api/spreadsheet/save'
            && $request->data() === ['JSONData' => '{"sheets":[]}', 'fileName' => 'Book', 'saveType' => 'Xlsx', 'pdfLayoutSettings' => '{}']
            && $request->hasHeader('Content-Type', 'application/x-www-form-urlencoded'));
    }

    public function test_save_accepts_multipart_forms(): void
    {
        Http::fake(['*' => Http::response('csv-bytes', 200, ['Content-Type' => 'text/csv'])]);

        $this->withToken($this->token())
            ->post('/api/spreadsheet/save', ['JSONData' => '{}', 'fileName' => 'Book', 'saveType' => 'Csv', 'attachment' => UploadedFile::fake()->create('x.xlsx')])
            ->assertOk()
            ->assertContent('csv-bytes');

        Http::assertSent(fn (Request $request): bool => $request->data() === ['JSONData' => '{}', 'fileName' => 'Book', 'saveType' => 'Csv']);
    }

    /**
     * @return array<string, array{0: array<string, string>}>
     */
    public static function invalidSaveForms(): array
    {
        $valid = ['JSONData' => '{}', 'fileName' => 'Book', 'saveType' => 'Xlsx'];

        return [
            'path in the file name' => [[...$valid, 'fileName' => '../../wwwroot/Book']],
            'absolute path' => [[...$valid, 'fileName' => '/tmp/Book']],
            'windows path' => [[...$valid, 'fileName' => 'C:\\Book']],
            'empty file name' => [[...$valid, 'fileName' => '']],
            'unknown save type' => [[...$valid, 'saveType' => 'Html']],
            'missing workbook' => [['fileName' => 'Book', 'saveType' => 'Xlsx']],
        ];
    }

    /**
     * @param  array<string, string>  $fields
     */
    #[DataProvider('invalidSaveForms')]
    public function test_invalid_save_forms_are_refused(array $fields): void
    {
        Http::fake();

        $this->postSaveForm($fields)->assertUnprocessable();

        Http::assertNothingSent();
    }

    public function test_actions_the_spreadsheet_does_not_need_are_refused(): void
    {
        Http::fake();
        $token = $this->token();

        foreach (['Open', 'Save', 'openFromUrl', 'saveToServer', 'anything'] as $action) {
            $this->withToken($token)->postJson('/api/spreadsheet/'.$action, ['url' => 'http://169.254.169.254/'])->assertNotFound();
        }

        Http::assertNothingSent();
    }
}
