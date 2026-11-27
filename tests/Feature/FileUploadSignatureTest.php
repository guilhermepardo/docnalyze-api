<?php

namespace Tests\Feature;

use App\Entities\Folder;
use App\Entities\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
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

    /**
     * The signature Cloudinary expects for these fields: SHA-1 of the sorted signed parameters + API secret.
     *
     * @param  array<string, mixed>  $fields
     */
    private function expectedSignature(array $fields): string
    {
        $signed = array_diff_key($fields, array_flip(['api_key', 'signature']));
        ksort($signed);

        return sha1(urldecode(http_build_query($signed)).'test-secret');
    }

    public function test_upload_signature_is_scoped_to_one_new_authenticated_pdf_in_the_users_folder(): void
    {
        $user = new User('Jane', 'Doe', 'jane@example.com', Hash::make('secret-password'));
        $this->em()->persist($user);
        $this->em()->flush();

        $response = $this->withToken(auth('api')->login($user))
            ->postJson('/api/files/upload-signature', ['filename' => 'Contract.PDF'])
            ->assertOk()
            ->assertJsonPath('upload_url', 'https://api.cloudinary.com/v1_1/test-cloud/image/upload')
            ->assertJsonPath('fields.api_key', 'test-key')
            ->assertJsonPath('fields.folder', 'docnalyze/users/'.$user->getId())
            ->assertJsonPath('fields.type', 'authenticated')
            ->assertJsonPath('fields.allowed_formats', 'pdf')
            ->assertJsonPath('fields.overwrite', 'false')
            ->assertJsonMissingPath('fields.api_secret');

        $fields = $response->json('fields');

        $this->assertTrue(Str::isUuid($fields['public_id']), 'The public ID is a new random ID, not the file name.');
        $this->assertSame($this->expectedSignature($fields), $fields['signature']);
        // Cloudinary accepts a timestamp for one hour: it is backdated so the signature works for 10 minutes only.
        $this->assertEqualsWithDelta(time() - 3000, $fields['timestamp'], 5);
        $this->assertEqualsWithDelta(time() + 600, strtotime($response->json('expires_at')), 5);
    }

    public function test_each_upload_signature_targets_a_different_public_id(): void
    {
        $user = new User('Jane', 'Doe', 'jane@example.com', Hash::make('secret-password'));
        $this->em()->persist($user);
        $this->em()->flush();
        $token = auth('api')->login($user);

        $first = $this->withToken($token)->postJson('/api/files/upload-signature', ['filename' => 'contract.pdf'])->json('fields.public_id');
        $second = $this->withToken($token)->postJson('/api/files/upload-signature', ['filename' => 'contract.pdf'])->json('fields.public_id');

        $this->assertNotSame($first, $second);
    }

    public function test_office_documents_upload_as_raw_files_that_keep_their_extension(): void
    {
        $user = new User('Jane', 'Doe', 'jane@example.com', Hash::make('secret-password'));
        $this->em()->persist($user);
        $this->em()->persist(new Folder($user, null, 'invoices'));
        $this->em()->flush();

        $response = $this->withToken(auth('api')->login($user))
            ->postJson('/api/files/upload-signature', ['filename' => 'budget.docx', 'folder' => 'invoices'])
            ->assertOk()
            ->assertJsonPath('upload_url', 'https://api.cloudinary.com/v1_1/test-cloud/raw/upload')
            ->assertJsonPath('fields.folder', 'docnalyze/users/'.$user->getId().'/invoices')
            ->assertJsonPath('fields.allowed_formats', 'docx');

        $fields = $response->json('fields');

        $this->assertStringEndsWith('.docx', $fields['public_id']);
        $this->assertTrue(Str::isUuid(Str::beforeLast($fields['public_id'], '.docx')));
        $this->assertSame($this->expectedSignature($fields), $fields['signature']);
    }

    public function test_upload_signature_for_a_file_type_that_is_not_allowed_is_refused(): void
    {
        $user = new User('Jane', 'Doe', 'jane@example.com', Hash::make('secret-password'));
        $this->em()->persist($user);
        $this->em()->flush();
        $token = auth('api')->login($user);

        foreach (['page.html', 'image.svg', 'tool.exe', 'macro.docm', 'budget.xlsx', 'legacy.xls', 'pdf', 'archive.pdf.zip'] as $filename) {
            $this->withToken($token)->postJson('/api/files/upload-signature', ['filename' => $filename])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('filename');
        }

        $this->withToken($token)->postJson('/api/files/upload-signature')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('filename');
    }

    public function test_upload_signature_for_a_missing_or_invalid_folder_is_refused(): void
    {
        $user = new User('Jane', 'Doe', 'jane@example.com', Hash::make('secret-password'));
        $this->em()->persist($user);
        $this->em()->flush();
        $token = auth('api')->login($user);

        $this->withToken($token)->postJson('/api/files/upload-signature', ['filename' => 'contract.pdf', 'folder' => 'missing'])->assertNotFound();
        $this->withToken($token)->postJson('/api/files/upload-signature', ['filename' => 'contract.pdf', 'folder' => '../other-user'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('folder');
    }
}
