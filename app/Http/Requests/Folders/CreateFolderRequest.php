<?php

namespace App\Http\Requests\Folders;

use App\Services\Cloudinary\CloudinaryService;
use Illuminate\Foundation\Http\FormRequest;

class CreateFolderRequest extends FormRequest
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
            // Relative to the user's root folder, e.g. "invoices/2026".
            'path' => ['required', 'string', 'max:255', 'regex:'.CloudinaryService::FOLDER_PATH_PATTERN],
        ];
    }
}
