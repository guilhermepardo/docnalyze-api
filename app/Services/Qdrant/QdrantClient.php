<?php

declare(strict_types=1);

namespace App\Services\Qdrant;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;

/**
 * Talks to the Qdrant vector database (docker compose service `qdrant`) over its REST API.
 *
 * Every method throws a {@see ConnectionException} when Qdrant cannot be reached and a
 * {@see RequestException} when it answers with an error.
 *
 * Qdrant knows nothing about the app's users: callers must store who owns a point in its payload
 * and filter by it, see {@see query()}.
 */
class QdrantClient
{
    public function __construct(
        private readonly string $url,
        private readonly ?string $apiKey,
        private readonly int $timeoutSeconds,
    ) {}

    public function collectionExists(string $collection): bool
    {
        return (bool) $this->request($collection)->get('/collections/{collection}/exists')->json('result.exists');
    }

    /**
     * @param  int  $vectorSize  Number of dimensions of the embedding model's vectors; it cannot be changed later.
     * @param  'Cosine'|'Dot'|'Euclid'|'Manhattan'  $distance
     */
    public function createCollection(string $collection, int $vectorSize, string $distance = 'Cosine'): void
    {
        $this->request($collection)->put('/collections/{collection}', [
            'vectors' => ['size' => $vectorSize, 'distance' => $distance],
        ]);
    }

    /**
     * Insert points, replacing the ones whose ID already exists. Returns once they are searchable.
     *
     * @param  list<array{id: string|int, vector: list<float>, payload: non-empty-array<string, mixed>}>  $points  String IDs must be UUIDs.
     */
    public function upsertPoints(string $collection, array $points): void
    {
        $this->request($collection)->put('/collections/{collection}/points?wait=true', ['points' => $points]);
    }

    /**
     * Delete every point matching the filter.
     *
     * @param  non-empty-array<string, mixed>  $filter  Qdrant filter, e.g. `['must' => [['key' => 'file_id', 'match' => ['value' => $id]]]]`.
     */
    public function deletePoints(string $collection, array $filter): void
    {
        $this->assertFilterIsNotEmpty($filter);

        $this->request($collection)->post('/collections/{collection}/points/delete?wait=true', ['filter' => $filter]);
    }

    /**
     * The points closest to a vector, best match first. The filter is mandatory so that a search
     * cannot return other users' data by omission.
     *
     * @param  list<float>  $vector
     * @param  non-empty-array<string, mixed>  $filter  Qdrant filter, see {@see deletePoints()}.
     * @return list<array{id: string|int, score: float, payload: array<string, mixed>}>
     */
    public function query(string $collection, array $vector, array $filter, int $limit = 10): array
    {
        $this->assertFilterIsNotEmpty($filter);

        return $this->request($collection)->post('/collections/{collection}/points/query', [
            'query' => $vector,
            'filter' => $filter,
            'limit' => $limit,
            'with_payload' => true,
        ])->json('result.points');
    }

    private function request(string $collection): PendingRequest
    {
        $request = Http::baseUrl($this->url)
            ->withUrlParameters(['collection' => $collection])
            ->acceptJson()
            ->timeout($this->timeoutSeconds)
            ->throw();

        return $this->apiKey === null ? $request : $request->withHeader('api-key', $this->apiKey);
    }

    /**
     * An empty filter matches every point in the collection.
     *
     * @param  array<string, mixed>  $filter
     */
    private function assertFilterIsNotEmpty(array $filter): void
    {
        if (array_filter($filter) === []) {
            throw new InvalidArgumentException('A Qdrant filter is required.');
        }
    }
}
