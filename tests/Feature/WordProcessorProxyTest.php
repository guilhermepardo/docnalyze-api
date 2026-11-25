<?php

namespace Tests\Feature;

use App\Entities\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\RefreshDoctrineSchema;
use Tests\TestCase;

class WordProcessorProxyTest extends TestCase
{
    use RefreshDoctrineSchema;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.word_processor.url' => 'http://word-processor.test']);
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

        $this->postJson('/api/word-processor/SystemClipboard', ['content' => '<p>Hi</p>'])->assertUnauthorized();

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

    public function test_proxy_returns_bad_gateway_when_the_service_is_down(): void
    {
        Http::fake(fn () => throw new ConnectionException('Connection refused'));

        $this->withToken($this->token())
            ->postJson('/api/word-processor/SystemClipboard', [])
            ->assertStatus(502)
            ->assertJson(['message' => 'The word processor service is unavailable.']);
    }
}
