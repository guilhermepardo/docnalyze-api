<?php

namespace Tests\Feature;

use App\Entities\Folder;
use App\Entities\User;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\RefreshDoctrineSchema;
use Tests\TestCase;

class FileUploadSignatureTest extends TestCase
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

    public function test_upload_signature_requires_a_token(): void
    {
        $this->postJson('/api/files/upload-signature')->assertUnauthorized();
    }

    public function test_upload_signature_is_scoped_to_the_users_folder_and_signed_with_the_api_secret(): void
    {
        $user = new User('Jane', 'Doe', 'jane@example.com', Hash::make('secret-password'));
        $this->em()->persist($user);
        $this->em()->flush();

        $response = $this->withToken(auth('api')->login($user))
            ->postJson('/api/files/upload-signature')
            ->assertOk()
            ->assertJsonPath('upload_url', 'https://api.cloudinary.com/v1_1/test-cloud/auto/upload')
            ->assertJsonPath('cloud_name', 'test-cloud')
            ->assertJsonPath('api_key', 'test-key')
            ->assertJsonPath('folder', 'docnalyze/users/'.$user->getId())
            ->assertJsonPath('source', 'uw')
            ->assertJsonPath('use_filename', true)
            ->assertJsonPath('unique_filename', false)
            ->assertJsonMissingPath('api_secret');

        $expectedSignature = sha1('folder=docnalyze/users/'.$user->getId().'&source=uw&timestamp='.$response->json('timestamp').'&unique_filename=false&use_filename=true'.'test-secret');

        $this->assertSame($expectedSignature, $response->json('signature'));
    }

    public function test_upload_signature_can_target_one_of_the_users_folders(): void
    {
        $user = new User('Jane', 'Doe', 'jane@example.com', Hash::make('secret-password'));
        $this->em()->persist($user);
        $this->em()->persist(new Folder($user, null, 'invoices'));
        $this->em()->flush();

        $response = $this->withToken(auth('api')->login($user))
            ->postJson('/api/files/upload-signature', ['folder' => 'invoices'])
            ->assertOk()
            ->assertJsonPath('folder', 'docnalyze/users/'.$user->getId().'/invoices');

        $expectedSignature = sha1('folder=docnalyze/users/'.$user->getId().'/invoices&source=uw&timestamp='.$response->json('timestamp').'&unique_filename=false&use_filename=true'.'test-secret');

        $this->assertSame($expectedSignature, $response->json('signature'));
    }

    public function test_upload_signature_for_a_missing_or_invalid_folder_is_refused(): void
    {
        $user = new User('Jane', 'Doe', 'jane@example.com', Hash::make('secret-password'));
        $this->em()->persist($user);
        $this->em()->flush();
        $token = auth('api')->login($user);

        $this->withToken($token)->postJson('/api/files/upload-signature', ['folder' => 'missing'])->assertNotFound();
        $this->withToken($token)->postJson('/api/files/upload-signature', ['folder' => '../other-user'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('folder');
    }
}
