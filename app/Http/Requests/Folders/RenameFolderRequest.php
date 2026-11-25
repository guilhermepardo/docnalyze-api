<?php

namespace App\Http\Requests\Folders;

use App\Services\Cloudinary\CloudinaryService;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Renames or moves the folder in the `{path}` route segment to `new_path`.
 */
class RenameFolderRequest extends FormRequest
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
        $folderPath = ['required', 'string', 'max:255', 'regex:'.CloudinaryService::FOLDER_PATH_PATTERN];

        return [
            'path' => $folderPath,
            'new_path' => [...$folderPath, 'different:path', function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && str_starts_with($value, $this->input('path').'/')) {
                    $fail('A folder cannot be moved into one of its own subfolders.');
                }
            }],
        ];
    }
}
