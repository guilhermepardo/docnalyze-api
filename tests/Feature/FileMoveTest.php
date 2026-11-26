<?php

namespace Tests\Feature;

use App\Entities\File;
use App\Entities\Folder;
use App\Entities\FolderAccess;
use App\Entities\FolderAccessType;
use App\Entities\User;
use App\Services\Cloudinary\CloudinaryService;
use Cloudinary\Cloudinary;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Psr\Http\Message\RequestInterface;
use Tests\Concerns\RefreshDoctrineSchema;
use Tests\TestCase;

class FileMoveTest extends TestCase
{
    use RefreshDoctrineSchema;

    /**
     * Asset updates sent to the fake Cloudinary Admin API.
     *
     * @var list<array{endpoint: string, parameters: array<string, mixed>}>
     */
    private array $assetUpdates = [];

    private ?int $cloudinaryErrorStatus = null;

    protected function setUp(): void
    {
        parent::setUp();

        $cloudinary = new Cloudinary('cloudinary://test-key:test-secret@test-cloud');
        $cloudinary->setHttpClient(new Client(['handler' => fn (RequestInterface $request) => $this->fakeAdminApi($request)]));

        $this->app->instance(CloudinaryService::class, new CloudinaryService($cloudinary, 'docnalyze'));
    }

    private function fakeAdminApi(RequestInterface $request): Response
    {
        if ($this->cloudinaryErrorStatus !== null) {
            return new Response($this->cloudinaryErrorStatus, ['Content-Type' => 'application/json'], json_encode(['error' => ['message' => 'Cloudinary error']], JSON_THROW_ON_ERROR));
        }

        parse_str((string) $request->getBody(), $parameters);
        $this->assetUpdates[] = [
            'endpoint' => rawurldecode(Str::after($request->getUri()->getPath(), '/v1_1/test-cloud/')),
            'parameters' => $parameters,
        ];

        return new Response(200, ['Content-Type' => 'application/json'], json_encode(['asset_folder' => $parameters['asset_folder'] ?? null], JSON_THROW_ON_ERROR));
    }

    private function createUser(string $email = 'jane@example.com'): User
    {
        $user = new User('Jane', 'Doe', $email, Hash::make('secret-password'));
        $this->em()->persist($user);
        $this->em()->flush();

        return $user;
    }

    private function createFolder(User $user, ?Folder $parent, string $name): Folder
    {
        $folder = new Folder($user, $parent, $name);
        $this->em()->persist($folder);
        $this->em()->flush();

        return $folder;
    }

    private function createFile(User $user, ?Folder $folder): File
    {
        $file = new File($user, Str::random(32));
        $file->placeIn($folder);
        $file->updateFromUpload('docnalyze/users/'.$user->getId().'/contract', 'image', 'authenticated', 'contract', 'pdf', 1024, 1762542000, 'https://res.cloudinary.com/test-cloud/contract.pdf');
        $this->em()->persist($file);
        $this->em()->flush();

        return $file;
    }

    private function folderIdOf(File $file): ?string
    {
        $this->em()->clear();

        return $this->em()->find(File::class, $file->getId())?->getFolder()?->getId();
    }

    public function test_moving_a_file_requires_a_token(): void
    {
        $this->patchJson('/api/files/'.Str::uuid7(), ['folder' => 'invoices'])->assertUnauthorized();
    }

    public function test_user_moves_a_file_into_a_subfolder(): void
    {
        $user = $this->createUser();
        $year = $this->createFolder($user, $this->createFolder($user, null, 'invoices'), '2026');
        $file = $this->createFile($user, null);

        $this->withToken(auth('api')->login($user))
            ->patchJson('/api/files/'.$file->getId(), ['folder' => 'invoices/2026'])
            ->assertOk()
            ->assertJsonPath('file.folder_id', $year->getId());

        $this->assertSame($year->getId(), $this->folderIdOf($file));
        $this->assertSame([[
            'endpoint' => 'resources/image/authenticated/'.$file->getPublicId(),
            'parameters' => ['asset_folder' => 'docnalyze/users/'.$user->getId().'/invoices/2026'],
        ]], $this->assetUpdates);
    }

    public function test_moving_a_file_records_activity_in_the_target_folder_and_every_folder_above_it(): void
    {
        $user = $this->createUser();
        $invoices = $this->createFolder($user, null, 'invoices');
        $year = $this->createFolder($user, $invoices, '2026');
        $file = $this->createFile($user, $this->createFolder($user, null, 'inbox'));

        $this->withToken(auth('api')->login($user))
            ->patchJson('/api/files/'.$file->getId(), ['folder' => 'invoices/2026'])
            ->assertOk();

        $this->assertEqualsCanonicalizing([
            [$invoices->getId(), FolderAccessType::FileMoved, $user->getId(), $file->getId()],
            [$year->getId(), FolderAccessType::FileMoved, $user->getId(), $file->getId()],
        ], $this->folderActivity());
    }

    public function test_user_moves_a_file_back_to_the_root_folder(): void
    {
        $user = $this->createUser();
        $file = $this->createFile($user, $this->createFolder($user, null, 'invoices'));

        $this->withToken(auth('api')->login($user))
            ->patchJson('/api/files/'.$file->getId(), ['folder' => null])
            ->assertOk()
            ->assertJsonPath('file.folder_id', null);

        $this->assertNull($this->folderIdOf($file));
        $this->assertSame('docnalyze/users/'.$user->getId(), $this->assetUpdates[0]['parameters']['asset_folder']);
        $this->assertSame([], $this->folderActivity(), 'Moving to the root folder records no folder activity.');
    }

    public function test_moving_a_file_into_the_folder_it_is_already_in_does_not_call_cloudinary(): void
    {
        $user = $this->createUser();
        $file = $this->createFile($user, $this->createFolder($user, null, 'invoices'));

        $this->withToken(auth('api')->login($user))
            ->patchJson('/api/files/'.$file->getId(), ['folder' => 'invoices'])
            ->assertOk();

        $this->assertSame([], $this->assetUpdates);
        $this->assertSame([], $this->folderActivity(), 'A file that does not move records no folder activity.');
    }

    /**
     * Recorded folder activity as [folder ID, type, user ID, file ID] rows.
     *
     * @return list<array{0: string, 1: FolderAccessType, 2: string, 3: ?string}>
     */
    private function folderActivity(): array
    {
        $this->em()->clear();

        return array_map(
            fn (FolderAccess $access): array => [$access->getFolder()->getId(), $access->getType(), $access->getUser()->getId(), $access->getFile()?->getId()],
            $this->em()->getRepository(FolderAccess::class)->findAll(),
        );
    }

    public function test_moving_into_a_missing_folder_is_not_found(): void
    {
        $user = $this->createUser();
        $file = $this->createFile($user, null);

        $this->withToken(auth('api')->login($user))
            ->patchJson('/api/files/'.$file->getId(), ['folder' => 'missing'])
            ->assertNotFound();

        $this->assertSame([], $this->assetUpdates);
    }

    public function test_folder_must_be_given_and_stay_inside_the_users_root_folder(): void
    {
        $user = $this->createUser();
        $file = $this->createFile($user, null);
        $token = auth('api')->login($user);

        $this->withToken($token)->patchJson('/api/files/'.$file->getId(), [])->assertJsonValidationErrors('folder');
        $this->withToken($token)->patchJson('/api/files/'.$file->getId(), ['folder' => '../other-user'])->assertJsonValidationErrors('folder');

        $this->assertSame([], $this->assetUpdates);
    }

    public function test_user_cannot_move_another_users_file_or_into_another_users_folder(): void
    {
        $owner = $this->createUser('owner@example.com');
        $otherUser = $this->createUser('other@example.com');
        $ownersFile = $this->createFile($owner, null);
        $this->createFolder($owner, null, 'invoices');
        $otherUsersFile = $this->createFile($otherUser, null);
        $token = auth('api')->login($otherUser);

        $this->withToken($token)->patchJson('/api/files/'.$ownersFile->getId(), ['folder' => null])->assertNotFound();
        $this->withToken($token)->patchJson('/api/files/'.$otherUsersFile->getId(), ['folder' => 'invoices'])->assertNotFound();

        $this->assertSame([], $this->assetUpdates);
    }

    public function test_cloudinary_failure_leaves_the_file_where_it_was(): void
    {
        $user = $this->createUser();
        $this->createFolder($user, null, 'invoices');
        $file = $this->createFile($user, null);
        $token = auth('api')->login($user);

        $this->cloudinaryErrorStatus = 420;
        $this->withToken($token)->patchJson('/api/files/'.$file->getId(), ['folder' => 'invoices'])->assertTooManyRequests();

        $this->cloudinaryErrorStatus = 404;
        $this->withToken($token)->patchJson('/api/files/'.$file->getId(), ['folder' => 'invoices'])->assertNotFound();

        $this->assertNull($this->folderIdOf($file));
    }
}
