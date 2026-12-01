<?php

namespace App\Http\Requests\Users;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Finds the one user registered under exactly `email`, e.g. to share a file with someone new.
 */
class LookupUserRequest extends FormRequest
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
            // A full address: partial text is never matched, so the endpoint cannot list users.
            'email' => ['required', 'string', 'email', 'max:255'],
        ];
    }

    public function email(): string
    {
        return trim($this->validated('email'));
    }
}
