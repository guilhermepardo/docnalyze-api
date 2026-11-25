<?php

namespace App\Http\Requests\Files;

use App\Services\Cloudinary\CloudinaryService;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Moves the file in the `{file}` route segment into `folder`.
 */
class MoveFileRequest extends FormRequest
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
            // Existing folder relative to the user's root folder, or null to move the file to the root folder.
            'folder' => ['present', 'nullable', 'string', 'max:255', 'regex:'.CloudinaryService::FOLDER_PATH_PATTERN],
        ];
    }
}
