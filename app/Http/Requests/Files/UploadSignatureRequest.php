<?php

namespace App\Http\Requests\Files;

use App\Services\Cloudinary\CloudinaryService;
use Illuminate\Foundation\Http\FormRequest;

class UploadSignatureRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // Existing folder to upload into, relative to the user's root folder; omit for the root folder.
            'folder' => ['sometimes', 'string', 'max:255', 'regex:'.CloudinaryService::FOLDER_PATH_PATTERN],
        ];
    }
}
