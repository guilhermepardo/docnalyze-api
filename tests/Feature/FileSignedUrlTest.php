<?php

namespace Tests\Feature;

use App\Entities\File;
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
        $user = new User('Jane', $email, Hash::make('secret-password'));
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
    }
}
