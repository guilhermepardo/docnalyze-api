<?php

namespace App\Http\Requests\Files;

use App\Entities\User;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Shares the file in the `{fileId}` route segment with the user registered under `email`.
 */
class ShareFileRequest extends FormRequest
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
            'email' => ['required', 'string', 'email', 'max:255', 'exists:'.User::class.',email'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'email.exists' => 'No user is registered with this email.',
        ];
    }
}
