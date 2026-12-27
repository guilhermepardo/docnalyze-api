<?php

namespace Tests\Feature;

use App\Entities\Activity;
use App\Entities\ActivityType;
use App\Entities\File;
use App\Entities\Folder;
use App\Entities\User;
use App\Services\Cloudinary\CloudinaryService;
use App\Services\Folders\FolderService;
use Cloudinary\Cloudinary;
use DateTimeImmutable;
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
        $user = new User('Jane', 'Doe', $email, Hash::make('secret-password'));
        $this->em()->persist($user);
        $this->em()->flush();

        return $user;
    }

    private function rootOf(User $user): string
    {
        return 'docnalyze/users/'.$user->getId();
    }

    /**
     * Create a folder (and its missing parents) both in the database and in the fake Cloudinary account.
     */
    private function createFolder(User $user, string $path): Folder
    {
        $this->addFolder($this->rootOf($user).'/'.$path);
        $folder = $this->app->make(FolderService::class)->findOrCreate($user, $path);
        $this->em()->flush();

        return $folder;
    }

    private function createFile(User $user, ?Folder $folder, string $name): File
    {
        $file = new File($user, Str::random(32));
        $file->placeIn($folder);
        $file->updateFromUpload($name, 'image', 'authenticated', $name, 'pdf', 1024, 1762542000, 'https://res.cloudinary.com/test-cloud/'.$name.'.pdf');
        $this->em()->persist($file);
        $this->em()->flush();

        return $file;
    }

    private function findFolder(User $user, string $path): ?Folder
    {
        $this->em()->clear();

        return $this->em()->getRepository(Folder::class)->findOneBy(['user' => $user->getId(), 'path' => $path]);
    }

    public function test_folder_endpoints_require_a_token(): void
    {
        $this->getJson('/api/folders')->assertUnauthorized();
        $this->getJson('/api/folders/invoices')->assertUnauthorized();
        $this->postJson('/api/folders', ['path' => 'invoices'])->assertUnauthorized();
        $this->patchJson('/api/folders/invoices', ['new_path' => 'bills'])->assertUnauthorized();
        $this->deleteJson('/api/folders/invoices')->assertUnauthorized();

        $this->assertSame(0, $this->cloudinaryRequestCount);
    }

    public function test_root_folder_lists_top_level_folders_then_files_in_one_list_sorted_by_name(): void
    {
        $user = $this->createUser();
        $this->createFolder($user, 'photos');
        $invoices = $this->createFolder($user, 'invoices');
        $this->createFolder($user, 'invoices/2026');
        $this->createFile($user, null, 'resume');
        $this->createFile($user, $invoices, 'nested-file');
        $this->cloudinaryRequestCount = 0;

        $this->withToken(auth('api')->login($user))
            ->getJson('/api/folders')
            ->assertOk()
            ->assertJsonPath('folder', null)
            ->assertJsonPath('items.*.type', ['folder', 'folder', 'file'])
            ->assertJsonPath('items.*.name', ['invoices', 'photos', 'resume']);

        $this->assertSame(0, $this->cloudinaryRequestCount);
    }

    public function test_folder_lists_its_direct_subfolders_and_files_in_one_list(): void
    {
        $user = $this->createUser();
        $invoices = $this->createFolder($user, 'invoices');
        $this->createFolder($user, 'invoices/2026/q1');
        $this->createFile($user, $invoices, 'receipt');
        $this->createFile($user, null, 'resume');

        $this->withToken(auth('api')->login($user))
            ->getJson('/api/folders/invoices')
            ->assertOk()
            ->assertJsonPath('folder.id', $invoices->getId())
            ->assertJsonPath('folder.path', 'invoices')
            ->assertJsonPath('items.*.type', ['folder', 'file'])
            ->assertJsonPath('items.*.name', ['2026', 'receipt'])
            ->assertJsonPath('items.0.path', 'invoices/2026')
            ->assertJsonPath('items.0.parent_id', $invoices->getId())
            ->assertJsonPath('items.1.folder_id', $invoices->getId());
    }

    public function test_folder_listings_leave_files_out_when_only_folders_are_asked_for(): void
    {
        $user = $this->createUser();
        $this->createFolder($user, 'photos');
        $invoices = $this->createFolder($user, 'invoices');
        $this->createFolder($user, 'invoices/2026');
        $this->createFile($user, null, 'resume');
        $this->createFile($user, $invoices, 'receipt');
        $token = auth('api')->login($user);

        $this->withToken($token)
            ->getJson('/api/folders?type=folder')
            ->assertOk()
            ->assertJsonPath('folder', null)
            ->assertJsonPath('items.*.type', ['folder', 'folder'])
            ->assertJsonPath('items.*.name', ['invoices', 'photos']);

        $this->withToken($token)
            ->getJson('/api/folders/invoices?type=folder')
            ->assertOk()
            ->assertJsonPath('folder.path', 'invoices')
            ->assertJsonPath('items.*.path', ['invoices/2026']);
    }

    public function test_an_unknown_listing_type_is_rejected(): void
    {
        $token = auth('api')->login($this->createUser());

        $this->withToken($token)->getJson('/api/folders?type=file')->assertUnprocessable()->assertJsonValidationErrors('type');
        $this->withToken($token)->getJson('/api/folders/invoices?type=file')->assertUnprocessable()->assertJsonValidationErrors('type');
    }

    public function test_empty_root_folder_and_missing_folder_are_listed_as_empty(): void
    {
        $user = $this->createUser();
        $token = auth('api')->login($user);

        $this->withToken($token)->getJson('/api/folders')->assertOk()->assertExactJson(['folder' => null, 'items' => []]);
        $this->withToken($token)->getJson('/api/folders/missing')->assertOk()->assertExactJson(['folder' => null, 'items' => []]);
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

        $folder = $this->findFolder($user, 'invoices/2026');
        $this->assertNotNull($folder);
        $this->assertSame('invoices', $folder->getParent()?->getPath());
        $this->assertNull($folder->getParent()->getParent());
    }

    public function test_creating_an_existing_folder_is_a_conflict(): void
    {
        $user = $this->createUser();
        $this->createFolder($user, 'invoices');
        $this->cloudinaryRequestCount = 0;

        $this->withToken(auth('api')->login($user))
            ->postJson('/api/folders', ['path' => 'invoices'])
            ->assertConflict();

        $this->assertSame(0, $this->cloudinaryRequestCount);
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

    public function test_user_moves_a_folder_together_with_its_subfolders_and_files(): void
    {
        $user = $this->createUser();
        $root = $this->rootOf($user);
        $invoices = $this->createFolder($user, 'invoices');
        $this->createFolder($user, 'invoices/2026/q1');
        $this->createFolder($user, 'invoices_old');
        $file = $this->createFile($user, $invoices, 'receipt');

        $this->withToken(auth('api')->login($user))
            ->patchJson('/api/folders/invoices', ['new_path' => 'archive/bills'])
            ->assertOk()
            ->assertJsonPath('folder.id', $invoices->getId())
            ->assertJsonPath('folder.path', 'archive/bills')
            ->assertJsonPath('folder.name', 'bills');

        $this->assertContains($root.'/archive/bills/2026', $this->folders);
        $this->assertNotContains($root.'/invoices', $this->folders);

        $this->assertNull($this->findFolder($user, 'invoices'));
        $this->assertSame('archive', $this->findFolder($user, 'archive/bills')?->getParent()?->getPath());
        $this->assertSame('archive/bills', $this->findFolder($user, 'archive/bills/2026')?->getParent()?->getPath());
        $this->assertNotNull($this->findFolder($user, 'archive/bills/2026/q1'));
        $this->assertNotNull($this->findFolder($user, 'invoices_old'));
        $this->assertSame($invoices->getId(), $this->em()->find(File::class, $file->getId())?->getFolder()?->getId());
    }

    public function test_moving_a_folder_into_another_folder_is_recorded_once(): void
    {
        $user = $this->createUser();
        $this->createFolder($user, 'archive/2026');
        $invoices = $this->createFolder($user, 'invoices');

        $this->withToken(auth('api')->login($user))
            ->patchJson('/api/folders/invoices', ['new_path' => 'archive/2026/invoices'])
            ->assertOk();

        $this->assertSame([[ActivityType::FolderMoved, $user->getId(), $invoices->getId()]], $this->activities());
    }

    public function test_renaming_a_folder_in_place_or_moving_it_to_the_root_folder_records_no_activity(): void
    {
        $user = $this->createUser();
        $this->createFolder($user, 'archive/invoices');
        $token = auth('api')->login($user);

        $this->withToken($token)->patchJson('/api/folders/archive/invoices', ['new_path' => 'archive/bills'])->assertOk();
        $this->withToken($token)->patchJson('/api/folders/archive/bills', ['new_path' => 'bills'])->assertOk();

        $this->assertSame([], $this->activities());
    }

    /**
     * Recorded activities as [type, user ID, file or folder ID] rows.
     *
     * @return list<array{0: ActivityType, 1: string, 2: string}>
     */
    private function activities(): array
    {
        $this->em()->clear();

        return array_map(
            fn (Activity $activity): array => [$activity->getType(), $activity->getUser()->getId(), $activity->getItem()->getId()],
            $this->em()->getRepository(Activity::class)->findAll(),
        );
    }

    public function test_folder_contents_include_each_items_last_interaction(): void
    {
        $owner = $this->createUser();
        $viewer = $this->createUser('viewer@example.com');
        $invoices = $this->createFolder($owner, 'invoices');
        $year = $this->createFolder($owner, 'invoices/2026');
        $similarlyNamed = $this->createFolder($owner, 'invoices_old');
        $contract = $this->createFile($owner, $year, 'contract');
        $receipt = $this->createFile($owner, null, 'receipt');
        $notes = $this->createFile($owner, null, 'notes');

        $this->recordAt('2026-11-01 09:00:00', new Activity(ActivityType::FolderMoved, $owner, $year));
        $this->recordAt('2026-11-02 10:00:00', new Activity(ActivityType::FileOpened, $owner, $contract));
        $this->recordAt('2026-11-03 12:30:00', new Activity(ActivityType::FileCommented, $viewer, $contract));
        $this->recordAt('2026-11-04 08:00:00', new Activity(ActivityType::FileShared, $owner, $contract, $viewer));
        // Two in the same second: the later one wins.
        $this->recordAt('2026-11-05 16:45:00', new Activity(ActivityType::FileOpened, $owner, $receipt));
        $this->recordAt('2026-11-05 16:45:00', new Activity(ActivityType::FileOpened, $viewer, $receipt));
        $this->em()->clear();
        $this->withToken(auth('api')->login($owner));

        $commented = [
            'type' => 'file_commented',
            'at' => '2026-11-03T12:30:00+00:00',
            'user' => ['id' => $viewer->getId(), 'first_name' => 'Jane', 'last_name' => 'Doe'],
            'item' => ['type' => 'file', 'id' => $contract->getId(), 'name' => 'contract'],
        ];

        $root = $this->lastInteractionsIn('');
        $this->assertSame($commented, $root[$invoices->getId()], 'What happens in a subfolder counts for the folders above it.');
        $this->assertNull($root[$similarlyNamed->getId()]);
        $this->assertNull($root[$notes->getId()]);
        $this->assertSame('file_accessed', $root[$receipt->getId()]['type']);
        $this->assertSame($viewer->getId(), $root[$receipt->getId()]['user']['id']);

        $this->assertSame([$year->getId() => $commented], $this->lastInteractionsIn('/invoices'));
        $this->assertSame([$contract->getId() => $commented], $this->lastInteractionsIn('/invoices/2026'));

        $this->recordAt('2026-11-06 09:00:00', new Activity(ActivityType::FolderMoved, $this->em()->find(User::class, $owner->getId()), $this->em()->find(Folder::class, $year->getId())));

        $this->assertSame(['type' => 'folder', 'id' => $year->getId(), 'name' => '2026'], $this->lastInteractionsIn('')[$invoices->getId()]['item']);
        $this->assertSame('folder_moved', $this->lastInteractionsIn('/invoices')[$year->getId()]['type']);
    }

    public function test_a_files_activities_move_with_it_to_its_new_folder(): void
    {
        $owner = $this->createUser();
        $inbox = $this->createFolder($owner, 'inbox');
        $archive = $this->createFolder($owner, 'archive');
        $contract = $this->createFile($owner, $inbox, 'contract');
        $this->recordAt('2026-11-01 09:00:00', new Activity(ActivityType::FileOpened, $owner, $contract));

        $contract->placeIn($archive);
        $this->em()->flush();
        $this->em()->clear();

        $interactions = $this->withToken(auth('api')->login($owner))->lastInteractionsIn('');
        $this->assertNull($interactions[$inbox->getId()]);
        $this->assertSame($contract->getId(), $interactions[$archive->getId()]['item']['id']);
    }

    /**
     * @return array<string, ?array<string, mixed>>
     */
    private function lastInteractionsIn(string $path): array
    {
        return array_column($this->getJson('/api/folders'.$path)->assertOk()->json('items'), 'last_interaction', 'id');
    }

    /**
     * Persist an activity and set its timestamp, which is otherwise the moment it is persisted.
     */
    private function recordAt(string $accessedAt, Activity $activity): void
    {
        $this->em()->persist($activity);
        $this->em()->flush();
        $this->em()->createQuery('UPDATE '.Activity::class.' activity SET activity.occurredAt = :at WHERE activity.id = :id')
            ->setParameter('at', new DateTimeImmutable($accessedAt), 'datetime_immutable')
            ->setParameter('id', $activity->getId())
            ->execute();
        $this->em()->refresh($activity);
    }

    public function test_renaming_fails_when_the_folder_is_missing_or_the_destination_exists(): void
    {
        $user = $this->createUser();
        $this->createFolder($user, 'invoices');
        $this->createFolder($user, 'bills');
        $token = auth('api')->login($user);
        $this->cloudinaryRequestCount = 0;

        $this->withToken($token)->patchJson('/api/folders/missing', ['new_path' => 'other'])->assertNotFound();
        $this->withToken($token)->patchJson('/api/folders/invoices', ['new_path' => 'bills'])->assertConflict();

        $this->assertSame(0, $this->cloudinaryRequestCount);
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
        $this->createFolder($user, 'invoices');

        $this->withToken(auth('api')->login($user))
            ->deleteJson('/api/folders/invoices')
            ->assertNoContent();

        $this->assertNotContains($this->rootOf($user).'/invoices', $this->folders);
        $this->assertNull($this->findFolder($user, 'invoices'));
    }

    public function test_deleting_a_folder_with_subfolders_or_files_is_a_conflict(): void
    {
        $user = $this->createUser();
        $root = $this->rootOf($user);
        $this->createFolder($user, 'invoices/2026');
        $this->createFile($user, $this->createFolder($user, 'photos'), 'beach');
        $this->createFolder($user, 'pending');
        // An upload Cloudinary already has but whose webhook has not been recorded yet.
        $this->assetFolders[] = $root.'/pending';
        $token = auth('api')->login($user);

        $this->withToken($token)->deleteJson('/api/folders/invoices')->assertConflict();
        $this->withToken($token)->deleteJson('/api/folders/photos')->assertConflict();
        $this->withToken($token)->deleteJson('/api/folders/pending')->assertConflict();

        $this->assertContains($root.'/invoices/2026', $this->folders);
        $this->assertContains($root.'/photos', $this->folders);
        $this->assertNotNull($this->findFolder($user, 'invoices'));
        $this->assertNotNull($this->findFolder($user, 'photos'));
        $this->assertNotNull($this->findFolder($user, 'pending'));
    }

    public function test_user_cannot_see_or_change_another_users_folders(): void
    {
        $owner = $this->createUser('owner@example.com');
        $otherUser = $this->createUser('other@example.com');
        $this->createFolder($owner, 'invoices');
        $this->createFile($owner, null, 'resume');
        $token = auth('api')->login($otherUser);

        $this->withToken($token)->getJson('/api/folders')->assertOk()->assertJsonCount(0, 'items');
        $this->withToken($token)->getJson('/api/folders/invoices')->assertOk()->assertExactJson(['folder' => null, 'items' => []]);
        $this->withToken($token)->deleteJson('/api/folders/invoices')->assertNotFound();
        $this->withToken($token)->patchJson('/api/folders/invoices', ['new_path' => 'mine'])->assertNotFound();

        $this->assertContains($this->rootOf($owner).'/invoices', $this->folders);
        $this->assertNotNull($this->findFolder($owner, 'invoices'));
    }

    public function test_cloudinary_rate_limit_is_reported_as_too_many_requests_and_nothing_is_stored(): void
    {
        $user = $this->createUser();
        $this->isRateLimited = true;

        $this->withToken(auth('api')->login($user))
            ->postJson('/api/folders', ['path' => 'invoices'])
            ->assertTooManyRequests();

        $this->assertNull($this->findFolder($user, 'invoices'));
    }
}
