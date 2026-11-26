<?php

namespace App\Http\Requests\Folders;

use App\Services\Cloudinary\CloudinaryService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Shows the folder in the `{path}` route segment. `type=folder` leaves its files out of the response.
 */
class ShowFolderRequest extends FormRequest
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
            'type' => ['sometimes', 'string', Rule::in(['folder'])],
        ];
    }

    /**
     * Whether only subfolders are listed, without the folder's files.
     */
    public function foldersOnly(): bool
    {
        return $this->query('type') === 'folder';
    }
}
