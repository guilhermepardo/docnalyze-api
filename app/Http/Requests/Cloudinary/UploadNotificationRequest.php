<?php

namespace App\Http\Requests\Cloudinary;

use App\Services\Cloudinary\CloudinaryService;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A webhook notification sent by Cloudinary. Only `upload` notifications carry the fields below;
 * other notification types are accepted and ignored by the controller.
 */
class UploadNotificationRequest extends FormRequest
{
    public function authorize(CloudinaryService $cloudinary): bool
    {
        return $cloudinary->isValidNotificationSignature(
            $this->getContent(),
            $this->header('X-Cld-Timestamp'),
            $this->header('X-Cld-Signature'),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $uploadOnly = 'exclude_unless:notification_type,upload';

        return [
            'notification_type' => ['required', 'string'],
            'asset_id' => [$uploadOnly, 'required', 'string', 'max:64'],
            'public_id' => [$uploadOnly, 'required', 'string', 'max:512'],
            'resource_type' => [$uploadOnly, 'required', 'string', 'max:16'],
            // Delivery type: `upload` (public), `private` or `authenticated`.
            'type' => [$uploadOnly, 'required', 'string', 'max:16'],
            'secure_url' => [$uploadOnly, 'required', 'url', 'max:2048'],
            'bytes' => [$uploadOnly, 'required', 'integer', 'min:0'],
            'version' => [$uploadOnly, 'required', 'integer', 'min:0'],
            'format' => [$uploadOnly, 'nullable', 'string', 'max:32'],
            'original_filename' => [$uploadOnly, 'nullable', 'string', 'max:255'],
            // Set in dynamic folder mode; in fixed folder mode the folder is the public ID's path.
            'asset_folder' => [$uploadOnly, 'nullable', 'string', 'max:512'],
        ];
    }

    public function isUpload(): bool
    {
        return $this->input('notification_type') === 'upload';
    }

    /**
     * The folder the asset was uploaded into.
     */
    public function folder(): string
    {
        $assetFolder = $this->input('asset_folder');

        if (is_string($assetFolder) && $assetFolder !== '') {
            return $assetFolder;
        }

        $publicId = (string) $this->input('public_id');

        return str_contains($publicId, '/') ? substr($publicId, 0, (int) strrpos($publicId, '/')) : '';
    }

    /**
     * Name to show for the file. Cloudinary omits `original_filename` for some upload sources.
     */
    public function originalFilename(): string
    {
        $originalFilename = $this->input('original_filename');

        if (is_string($originalFilename) && $originalFilename !== '') {
            return $originalFilename;
        }

        return basename((string) $this->input('public_id'));
    }
}
