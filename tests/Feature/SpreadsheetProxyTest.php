<?php

namespace Tests\Feature;

use App\Entities\User;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\RefreshDoctrineSchema;
use Tests\TestCase;

class SpreadsheetProxyTest extends TestCase
{
    use RefreshDoctrineSchema;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.spreadsheet.url' => 'http://spreadsheet.test']);
    }

    private function token(): string
    {
        $user = new User('Jane', 'Doe', 'jane@example.com', Hash::make('secret-password'));
        $this->em()->persist($user);
        $this->em()->flush();

        return auth('api')->login($user);
    }

    public function test_proxy_requires_a_token(): void
    {
        Http::fake();

        $this->post('/api/spreadsheet/open', ['files' => UploadedFile::fake()->create('book.xlsx')], ['Accept' => 'application/json'])
            ->assertUnauthorized();

        Http::assertNothingSent();
    }

    public function test_proxy_forwards_opened_workbooks(): void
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

    public function test_proxy_forwards_save_forms_and_returns_the_download(): void
    {
        Http::fake([
            'http://spreadsheet.test/api/spreadsheet/save' => Http::response('xlsx-bytes', 200, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => 'attachment; filename=Book.xlsx',
            ]),
        ]);

        $this->call('POST', '/api/spreadsheet/save', [], [], [], [
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->token(),
        ], 'fileName=Book&saveType=Xlsx')
            ->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename=Book.xlsx')
            ->assertContent('xlsx-bytes');

        Http::assertSent(fn (Request $request): bool => $request->body() === 'fileName=Book&saveType=Xlsx'
            && $request->hasHeader('Content-Type', 'application/x-www-form-urlencoded'));
    }
}
