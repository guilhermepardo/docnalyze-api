<?php

namespace Tests\Feature;

use App\Entities\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\RefreshDoctrineSchema;
use Tests\TestCase;

class PdfViewerProxyTest extends TestCase
{
    use RefreshDoctrineSchema;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.pdfviewer.url' => 'http://pdfviewer.test']);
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

        $this->postJson('/api/pdfviewer/Load', ['document' => 'contract.pdf'])->assertUnauthorized();

        Http::assertNothingSent();
    }

    public function test_proxy_forwards_the_action_and_body_and_returns_the_upstream_response(): void
    {
        Http::fake([
            'http://pdfviewer.test/api/PdfViewer/Load' => Http::response(['pageCount' => 3], 200),
        ]);

        $this->withToken($this->token())
            ->postJson('/api/pdfviewer/Load', ['document' => 'contract.pdf', 'isFileName' => true])
            ->assertOk()
            ->assertExactJson(['pageCount' => 3]);

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'http://pdfviewer.test/api/PdfViewer/Load'
            && $request->data() === ['document' => 'contract.pdf', 'isFileName' => true]);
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
            ->postJson('/api/pdfviewer/Load', ['document' => 'contract.pdf'])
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
