<?php

namespace App\Http\Requests\Users;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Finds users to share a file with: `search` is matched against the names and emails of people
 * the user already shares files with, and against everyone else's exact email.
 */
class SearchUsersRequest extends FormRequest
{
    public const int DEFAULT_LIMIT = 10;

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
            // At least 2 characters, so a single letter does not list every person already shared with.
            'search' => ['required', 'string', 'min:2', 'max:255'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:20'],
        ];
    }

    /**
     * The trimmed, lowercased search text.
     */
    public function term(): string
    {
        return mb_strtolower(trim($this->validated('search')));
    }

    public function limit(): int
    {
        return (int) $this->validated('limit', self::DEFAULT_LIMIT);
    }
}
