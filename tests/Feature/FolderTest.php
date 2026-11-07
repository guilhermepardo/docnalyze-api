<?php

namespace Tests\Feature;

use App\Entities\User;
use App\Services\Cloudinary\CloudinaryService;
use Cloudinary\Cloudinary;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;
use Tests\Concerns\RefreshDoctrineSchema;
use Tests\TestCase;

class FolderTest extends TestCase
{
    use RefreshDoctrineSchema;

    /**
     * Full paths of the folders in the fake Cloudinary account.
     *
     * @var list<string>
     */
    private array $folders = [];

    /**
     * Asset folder of each asset in the fake Cloudinary account.
     *
     * @var list<string>
     */
    private array $assetFolders = [];

    private int $cloudinaryRequestCount = 0;

    private bool $isRateLimited = false;

    protected function setUp(): void
    {
        parent::setUp();

        $cloudinary = new Cloudinary('cloudinary://test-key:test-secret@test-cloud');
        $cloudinary->setHttpClient(new Client(['handler' => fn (RequestInterface $request) => $this->fakeAdminApi($request)]));

        $this->app->instance(CloudinaryService::class, new CloudinaryService($cloudinary, 'docnalyze'));
    }

    /**
     * In-memory stand-in for the Cloudinary Admin API folder endpoints the service calls.
     */
    private function fakeAdminApi(RequestInterface $request): Response
    {
        $this->cloudinaryRequestCount++;

        if ($this->isRateLimited) {
            return $this->cloudinaryError(420, 'Rate Limit Exceeded');
        }

        $endpoint = rawurldecode(Str::after($request->getUri()->getPath(), '/v1_1/test-cloud/'));

        if ($endpoint === 'resources/by_asset_folder') {
            parse_str($request->getUri()->getQuery(), $query);
            $assets = array_values(array_filter($this->assetFolders, fn (string $folder): bool => $folder === $query['asset_folder']));

            return $this->cloudinaryJson(['resources' => array_map(fn (string $folder): array => ['asset_folder' => $folder], $assets)]);
        }

        $path = Str::after($endpoint, 'folders/');
        $exists = in_array($path, $this->folders, true);

        return match ($request->getMethod()) {
            'GET' => $exists
                ? $this->cloudinaryJson(['folders' => array_values(array_filter($this->folders, fn (string $folder): bool => dirname($folder) === $path))])
                : $this->cloudinaryError(404, "Can't find folder with path {$path}"),
            'POST' => $this->cloudinaryJson(['success' => true, 'path' => $this->addFolder($path)]),
            'PUT' => $this->cloudinaryJson(['from' => $path, 'to' => $this->moveFolder($path, $this->requestParameter($request, 'to_folder'))]),
            'DELETE' => $this->cloudinaryJson(['deleted' => $this->removeFolder($path)]),
        };
    }

    private function addFolder(string $path): string
    {
        for ($folder = $path; $folder !== '.'; $folder = dirname($folder)) {
            if (! in_array($folder, $this->folders, true)) {
                $this->folders[] = $folder;
            }
        }

        return $path;
    }

    private function moveFolder(string $from, string $to): string
    {
        $this->folders = array_map(
            fn (string $folder): string => $folder === $from || str_starts_with($folder, $from.'/') ? $to.substr($folder, strlen($from)) : $folder,
            $this->folders,
        );
        $this->addFolder($to);

        return $to;
    }

    /**
     * @return list<string>
     */
    private function removeFolder(string $path): array
    {
        $this->folders = array_values(array_filter($this->folders, fn (string $folder): bool => $folder !== $path && ! str_starts_with($folder, $path.'/')));

        return [$path];
    }

    private function requestParameter(RequestInterface $request, string $name): string
    {
        $body = (string) $request->getBody();
        $parameters = json_decode($body, true);

        if (! is_array($parameters)) {
            parse_str($body, $parameters);
        }

        return (string) $parameters[$name];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function cloudinaryJson(array $data): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode($data, JSON_THROW_ON_ERROR));
    }

    private function cloudinaryError(int $status, string $message): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], json_encode(['error' => ['message' => $message]], JSON_THROW_ON_ERROR));
    }

    private function createUser(string $email = 'jane@example.com'): User
    {
        $user = new User('Jane', $email, Hash::make('secret-password'));
        $this->em()->persist($user);
        $this->em()->flush();

        return $user;
    }

    private function rootOf(User $user): string
    {
        return 'docnalyze/users/'.$user->getId();
    }

    public function test_folder_endpoints_require_a_token(): void
    {
        $this->postJson('/api/folders', ['path' => 'invoices'])->assertUnauthorized();
        $this->patchJson('/api/folders/invoices', ['new_path' => 'bills'])->assertUnauthorized();
        $this->deleteJson('/api/folders/invoices')->assertUnauthorized();

        $this->assertSame(0, $this->cloudinaryRequestCount);
    }

    public function test_user_creates_a_nested_folder_inside_their_root_folder(): void
    {
        $user = $this->createUser();

        $this->withToken(auth('api')->login($user))
            ->postJson('/api/folders', ['path' => 'invoices/2026'])
            ->assertCreated()
            ->assertJsonPath('folder.path', 'invoices/2026')
            ->assertJsonPath('folder.name', '2026');

        $this->assertContains($this->rootOf($user).'/invoices/2026', $this->folders);
    }

    public function test_creating_an_existing_folder_is_a_conflict(): void
    {
        $user = $this->createUser();
        $this->folders[] = $this->rootOf($user).'/invoices';

        $this->withToken(auth('api')->login($user))
            ->postJson('/api/folders', ['path' => 'invoices'])
            ->assertConflict();
    }

    #[DataProvider('invalidFolderPaths')]
    public function test_paths_that_could_leave_the_users_root_folder_are_rejected(string $path): void
    {
        $user = $this->createUser();

        $this->withToken(auth('api')->login($user))
            ->postJson('/api/folders', ['path' => $path])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('path');

        $this->assertSame(0, $this->cloudinaryRequestCount);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidFolderPaths(): array
    {
        return [
            'parent directory' => ['../other-user'],
            'nested parent directory' => ['invoices/../../other-user'],
            'current directory' => ['.'],
            'absolute path' => ['/docnalyze'],
            'empty segment' => ['invoices//2026'],
            'trailing slash' => ['invoices/'],
            'space around a name' => ['invoices /2026'],
            'reserved character' => ['invoices?x=1'],
        ];
    }

    public function test_user_renames_a_folder_together_with_its_subfolders(): void
    {
        $user = $this->createUser();
        $root = $this->rootOf($user);
        array_push($this->folders, $root, $root.'/invoices', $root.'/invoices/2026');

        $this->withToken(auth('api')->login($user))
            ->patchJson('/api/folders/invoices', ['new_path' => 'archive/bills'])
            ->assertOk()
            ->assertJsonPath('folder.path', 'archive/bills');

        $this->assertContains($root.'/archive/bills/2026', $this->folders);
        $this->assertNotContains($root.'/invoices', $this->folders);
    }

    public function test_renaming_fails_when_the_folder_is_missing_or_the_destination_exists(): void
    {
        $user = $this->createUser();
        array_push($this->folders, $this->rootOf($user).'/invoices', $this->rootOf($user).'/bills');
        $token = auth('api')->login($user);

        $this->withToken($token)->patchJson('/api/folders/missing', ['new_path' => 'other'])->assertNotFound();
        $this->withToken($token)->patchJson('/api/folders/invoices', ['new_path' => 'bills'])->assertConflict();
    }

    public function test_a_folder_cannot_be_moved_into_itself(): void
    {
        $user = $this->createUser();

        $this->withToken(auth('api')->login($user))
            ->patchJson('/api/folders/invoices', ['new_path' => 'invoices/2026'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('new_path');
    }

    public function test_user_deletes_an_empty_folder(): void
    {
        $user = $this->createUser();
        $this->folders[] = $this->rootOf($user).'/invoices';

        $this->withToken(auth('api')->login($user))
            ->deleteJson('/api/folders/invoices')
            ->assertNoContent();

        $this->assertNotContains($this->rootOf($user).'/invoices', $this->folders);
    }

    public function test_deleting_a_folder_with_subfolders_or_files_is_a_conflict(): void
    {
        $user = $this->createUser();
        $root = $this->rootOf($user);
        array_push($this->folders, $root.'/invoices', $root.'/invoices/2026', $root.'/photos');
        $this->assetFolders[] = $root.'/photos';
        $token = auth('api')->login($user);

        $this->withToken($token)->deleteJson('/api/folders/invoices')->assertConflict();
        $this->withToken($token)->deleteJson('/api/folders/photos')->assertConflict();

        $this->assertContains($root.'/invoices/2026', $this->folders);
        $this->assertContains($root.'/photos', $this->folders);
    }

    public function test_user_cannot_change_folders_in_another_users_root_folder(): void
    {
        $owner = $this->createUser('owner@example.com');
        $otherUser = $this->createUser('other@example.com');
        $this->folders[] = $this->rootOf($owner).'/invoices';
        $token = auth('api')->login($otherUser);

        $this->withToken($token)->deleteJson('/api/folders/invoices')->assertNotFound();
        $this->withToken($token)->patchJson('/api/folders/invoices', ['new_path' => 'mine'])->assertNotFound();

        $this->assertSame([$this->rootOf($owner).'/invoices'], $this->folders);
    }

    public function test_cloudinary_rate_limit_is_reported_as_too_many_requests(): void
    {
        $user = $this->createUser();
        $this->isRateLimited = true;

        $this->withToken(auth('api')->login($user))
            ->postJson('/api/folders', ['path' => 'invoices'])
            ->assertTooManyRequests();
    }
}
