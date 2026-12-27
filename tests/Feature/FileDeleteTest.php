<?php

namespace Tests\Feature;

use App\Entities\Activity;
use App\Entities\ActivityType;
use App\Entities\File;
use App\Entities\FileShare;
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

class FileDeleteTest extends TestCase
{
    use RefreshDoctrineSchema;

    /**
     * Requests sent to the fake Cloudinary Upload API.
     *
     * @var list<array{endpoint: string, parameters: array<string, mixed>}>
     */
    private array $cloudinaryRequests = [];

    private ?int $cloudinaryErrorStatus = null;

    /** What Cloudinary answers a destroy with: `ok`, or `not found` for an asset already gone. */
    private string $destroyResult = 'ok';

    protected function setUp(): void
    {
        parent::setUp();

        $cloudinary = new Cloudinary('cloudinary://test-key:test-secret@test-cloud');
        $cloudinary->setHttpClient(new Client(['handler' => function (RequestInterface $request): Response {
            if ($this->cloudinaryErrorStatus !== null) {
                return new Response($this->cloudinaryErrorStatus, ['Content-Type' => 'application/json'], '{"error":{"message":"Cloudinary error"}}');
            }

            parse_str((string) $request->getBody(), $parameters);
            $this->cloudinaryRequests[] = [
                'endpoint' => Str::after($request->getUri()->getPath(), '/v1_1/test-cloud/'),
                'parameters' => $parameters,
            ];

            return new Response(200, ['Content-Type' => 'application/json'], json_encode(['result' => $this->destroyResult], JSON_THROW_ON_ERROR));
        }]));

        $this->app->instance(CloudinaryService::class, new CloudinaryService($cloudinary, 'docnalyze'));
    }

    private function createUser(string $email = 'jane@example.com'): User
    {
        $user = new User('Jane', 'Doe', $email, Hash::make('secret-password'));
        $this->em()->persist($user);
        $this->em()->flush();

        return $user;
    }

    private function createFile(User $user): File
    {
        $file = new File($user, Str::random(32));
        $file->updateFromUpload('docnalyze/users/'.$user->getId().'/0199a1b2-report.docx', 'raw', 'authenticated', 'report', null, 1024, 1762542000, 'https://res.cloudinary.com/test-cloud/report.docx');
        $this->em()->persist($file);
        $this->em()->flush();

        return $file;
    }

    private function isStored(File $file): bool
    {
        $this->em()->clear();

        return $this->em()->find(File::class, $file->getId()) !== null;
    }

    public function test_deleting_a_file_requires_a_token(): void
    {
        $this->deleteJson('/api/files/'.Str::uuid7())->assertUnauthorized();
    }

    public function test_user_deletes_their_file_from_cloudinary_and_the_database(): void
    {
        $user = $this->createUser();
        $file = $this->createFile($user);

        $this->withToken(auth('api')->login($user))
            ->deleteJson('/api/files/'.$file->getId())
            ->assertNoContent();

        $this->assertFalse($this->isStored($file));
        $this->assertCount(1, $this->cloudinaryRequests);
        $this->assertSame('raw/destroy', $this->cloudinaryRequests[0]['endpoint']);
        $this->assertSame('docnalyze/users/'.$user->getId().'/0199a1b2-report.docx', $this->cloudinaryRequests[0]['parameters']['public_id']);
        $this->assertSame('authenticated', $this->cloudinaryRequests[0]['parameters']['type']);
    }

    public function test_deleting_a_file_removes_its_shares_and_access_history(): void
    {
        $user = $this->createUser();
        $other = $this->createUser('john@example.com');
        $file = $this->createFile($user);
        $this->em()->persist(new FileShare($file, $other));
        $this->em()->persist(new Activity(ActivityType::FileOpened, $other, $file));
        $this->em()->flush();

        $this->withToken(auth('api')->login($user))
            ->deleteJson('/api/files/'.$file->getId())
            ->assertNoContent();

        $this->em()->clear();
        $this->assertCount(0, $this->em()->getRepository(FileShare::class)->findAll());
        $this->assertCount(0, $this->em()->getRepository(Activity::class)->findAll());
    }

    public function test_file_already_gone_from_cloudinary_is_still_deleted(): void
    {
        $user = $this->createUser();
        $file = $this->createFile($user);
        $this->destroyResult = 'not found';

        $this->withToken(auth('api')->login($user))
            ->deleteJson('/api/files/'.$file->getId())
            ->assertNoContent();

        $this->assertFalse($this->isStored($file));
    }

    public function test_user_cannot_delete_another_users_file(): void
    {
        $owner = $this->createUser();
        $file = $this->createFile($owner);
        $other = $this->createUser('john@example.com');
        $this->em()->persist(new FileShare($file, $other));
        $this->em()->flush();

        $this->withToken(auth('api')->login($other))
            ->deleteJson('/api/files/'.$file->getId())
            ->assertNotFound();

        $this->assertTrue($this->isStored($file));
        $this->assertCount(0, $this->cloudinaryRequests);
    }

    public function test_cloudinary_rate_limit_keeps_the_file(): void
    {
        $user = $this->createUser();
        $file = $this->createFile($user);
        $this->cloudinaryErrorStatus = 420;

        $this->withToken(auth('api')->login($user))
            ->deleteJson('/api/files/'.$file->getId())
            ->assertStatus(429);

        $this->assertTrue($this->isStored($file));
    }
}
