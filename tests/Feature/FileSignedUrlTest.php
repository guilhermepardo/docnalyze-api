<?php

namespace Tests\Feature;

use App\Entities\File;
use App\Entities\FileAccess;
use App\Entities\FileShare;
use App\Entities\Folder;
use App\Entities\FolderAccess;
use App\Entities\FolderAccessType;
use App\Entities\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshDoctrineSchema;
use Tests\TestCase;

class FileSignedUrlTest extends TestCase
{
    use RefreshDoctrineSchema;

    protected function setUp(): void
    {
        parent::setUp();

        config([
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

    private function createFile(User $user, string $resourceType = 'image', ?string $format = 'pdf', string $name = 'contract'): File
    {
        $file = new File($user, Str::random(32));
        $file->updateFromUpload('docnalyze/users/'.$user->getId().'/'.$name, $resourceType, $name, $format, 1024, 1762542000, 'https://res.cloudinary.com/test-cloud/'.$name);
        $this->em()->persist($file);
        $this->em()->flush();

        return $file;
    }

    /**
     * @return array<string, string>
     */
    private function queryOf(string $url): array
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return $query;
    }

    public function test_signed_url_requires_a_token(): void
    {
        $this->getJson('/api/files/'.Str::uuid7().'/url')->assertUnauthorized();
    }

    public function test_owner_gets_a_signed_url_that_expires(): void
    {
        $user = $this->createUser();
        $file = $this->createFile($user);

        $response = $this->withToken(auth('api')->login($user))
            ->getJson('/api/files/'.$file->getId().'/url')
            ->assertOk();

        $url = $response->json('url');
        $query = $this->queryOf($url);
        $expiresAt = strtotime($response->json('expires_at'));

        $this->assertStringStartsWith('https://api.cloudinary.com/v1_1/test-cloud/image/download?', $url);
        $this->assertSame($file->getPublicId(), $query['public_id']);
        $this->assertSame('pdf', $query['format']);
        $this->assertSame('upload', $query['type']);
        $this->assertSame((string) $expiresAt, $query['expires_at']);
        $this->assertEqualsWithDelta(time() + 600, $expiresAt, 5);

        $signedParameters = Arr::except($query, ['signature', 'api_key']);
        ksort($signedParameters);
        $this->assertSame(sha1(urldecode(http_build_query($signedParameters)).'test-secret'), $query['signature']);
    }

    public function test_raw_file_url_uses_the_raw_resource_type_and_no_format(): void
    {
        $user = $this->createUser();
        $file = $this->createFile($user, 'raw', null, 'notes.docx');

        $url = $this->withToken(auth('api')->login($user))
            ->getJson('/api/files/'.$file->getId().'/url')
            ->assertOk()
            ->json('url');

        $this->assertStringStartsWith('https://api.cloudinary.com/v1_1/test-cloud/raw/download?', $url);
        $this->assertSame($file->getPublicId(), $this->queryOf($url)['public_id']);
    }

    public function test_only_the_owner_gets_a_signed_url(): void
    {
        $owner = $this->createUser('owner@example.com');
        $file = $this->createFile($owner);
        $token = auth('api')->login($this->createUser('other@example.com'));

        $this->withToken($token)->getJson('/api/files/'.$file->getId().'/url')->assertNotFound()->assertJsonMissingPath('url');
        $this->withToken($token)->getJson('/api/files/'.Str::uuid7().'/url')->assertNotFound();

        $this->assertSame([], $this->em()->getRepository(FileAccess::class)->findAll());
    }

    public function test_each_signed_url_is_recorded_as_a_file_access(): void
    {
        $owner = $this->createUser('owner@example.com');
        $file = $this->createFile($owner);
        $viewer = $this->createUser('viewer@example.com');
        $this->em()->persist(new FileShare($file, $viewer));
        $this->em()->flush();

        $this->withToken(auth('api')->login($owner))
            ->withHeader('User-Agent', 'OwnerBrowser/1.0')
            ->getJson('/api/files/'.$file->getId().'/url')
            ->assertOk();
        $this->withToken(auth('api')->login($viewer))
            ->withHeader('User-Agent', 'ViewerBrowser/1.0')
            ->getJson('/api/files/'.$file->getId().'/url')
            ->assertOk();

        $this->em()->clear();
        $accesses = $this->em()->getRepository(FileAccess::class)->findBy(['file' => $file->getId()], ['accessedAt' => 'ASC', 'id' => 'ASC']);

        $this->assertCount(2, $accesses);
        $this->assertSame([$owner->getId(), $viewer->getId()], array_map(fn (FileAccess $access): string => $access->getUser()->getId(), $accesses));
        $this->assertSame(['OwnerBrowser/1.0', 'ViewerBrowser/1.0'], array_map(fn (FileAccess $access): ?string => $access->getUserAgent(), $accesses));
        $this->assertSame('127.0.0.1', $accesses[0]->getIpAddress());
        $this->assertEqualsWithDelta(time(), $accesses[0]->getAccessedAt()->getTimestamp(), 5);
        $this->assertSame([], $this->em()->getRepository(FolderAccess::class)->findAll(), 'A file in the root folder records no folder activity.');
    }

    public function test_accessing_a_file_records_activity_in_its_folder_and_every_folder_above_it(): void
    {
        $owner = $this->createUser('owner@example.com');
        $invoices = new Folder($owner, null, 'invoices');
        $year = new Folder($owner, $invoices, '2026');
        $sibling = new Folder($owner, $invoices, '2025');
        $otherUsersFolder = new Folder($this->createUser('other@example.com'), null, 'invoices');
        foreach ([$invoices, $year, $sibling, $otherUsersFolder] as $folder) {
            $this->em()->persist($folder);
        }
        $file = $this->createFile($owner);
        $file->placeIn($year);
        $this->em()->flush();

        $viewer = $this->createUser('viewer@example.com');
        $this->em()->persist(new FileShare($file, $viewer));
        $this->em()->flush();

        $this->withToken(auth('api')->login($viewer))->getJson('/api/files/'.$file->getId().'/url')->assertOk();

        $this->em()->clear();
        $folderAccesses = $this->em()->getRepository(FolderAccess::class)->findAll();
        $folderIds = array_map(fn (FolderAccess $access): string => $access->getFolder()->getId(), $folderAccesses);
        sort($folderIds);
        $expectedFolderIds = [$invoices->getId(), $year->getId()];
        sort($expectedFolderIds);

        $this->assertSame($expectedFolderIds, $folderIds);
        foreach ($folderAccesses as $folderAccess) {
            $this->assertSame(FolderAccessType::FileAccessed, $folderAccess->getType());
            $this->assertSame($viewer->getId(), $folderAccess->getUser()->getId());
            $this->assertSame($file->getId(), $folderAccess->getFile()?->getId());
            $this->assertNull($folderAccess->getMovedFolder());
        }
    }
}
