<?php

namespace App\Http\Requests\Folders;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Lists the user's root folder. `type=folder` leaves its files out of the response.
 */
class ListFolderRequest extends FormRequest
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
