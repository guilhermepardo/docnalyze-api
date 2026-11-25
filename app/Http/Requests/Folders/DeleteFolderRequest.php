<?php

namespace App\Http\Requests\Folders;

use App\Services\Cloudinary\CloudinaryService;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Deletes the folder in the `{path}` route segment.
 */
class DeleteFolderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['path' => $this->route('path')]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'path' => ['required', 'string', 'max:255', 'regex:'.CloudinaryService::FOLDER_PATH_PATTERN],
        ];
    }
}
