<?php

namespace Tests\Feature;

use App\Services\Qdrant\QdrantClient;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class QdrantClientTest extends TestCase
{
    private const array FILTER = ['must' => [['key' => 'user_id', 'match' => ['value' => 'user-1']]]];

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        config(['services.qdrant' => ['url' => 'http://qdrant.test', 'api_key' => 'secret', 'timeout' => 5]]);
    }

    public function test_query_sends_the_filter_and_api_key_and_returns_the_points(): void
    {
        $points = [['id' => 1, 'score' => 0.9, 'payload' => ['user_id' => 'user-1']]];
        Http::fake(['qdrant.test/*' => Http::response(['result' => ['points' => $points]])]);

        $result = app(QdrantClient::class)->query('chunks', [0.1, 0.2], self::FILTER, 3);

        $this->assertSame($points, $result);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'http://qdrant.test/collections/chunks/points/query'
            && $request->hasHeader('api-key', 'secret')
            && $request['filter'] === self::FILTER
            && $request['limit'] === 3);
    }

    public function test_no_api_key_header_is_sent_when_the_key_is_empty(): void
    {
        config(['services.qdrant.api_key' => '']);
        Http::fake(['qdrant.test/*' => Http::response(['result' => ['exists' => true]])]);

        $this->assertTrue(app(QdrantClient::class)->collectionExists('chunks'));

        Http::assertSent(fn (Request $request): bool => ! $request->hasHeader('api-key'));
    }

    public function test_error_responses_throw(): void
    {
        Http::fake(['qdrant.test/*' => Http::response(['status' => ['error' => 'Wrong input']], 400)]);

        $this->expectException(RequestException::class);

        app(QdrantClient::class)->createCollection('chunks', 2);
    }

    /**
     * @param  array<string, mixed>  $filter
     */
    #[DataProvider('emptyFilters')]
    public function test_points_cannot_be_deleted_without_a_filter(array $filter): void
    {
        Http::fake();

        try {
            app(QdrantClient::class)->deletePoints('chunks', $filter);
            $this->fail('An empty filter was accepted.');
        } catch (InvalidArgumentException) {
            Http::assertNothingSent();
        }
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function emptyFilters(): array
    {
        return ['empty' => [[]], 'no conditions' => [['must' => []]]];
    }
}
