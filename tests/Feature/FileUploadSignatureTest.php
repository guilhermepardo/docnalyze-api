<?php

namespace Tests\Feature;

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
        $user = new User('Jane', 'jane@example.com', Hash::make('secret-password'));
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
}
