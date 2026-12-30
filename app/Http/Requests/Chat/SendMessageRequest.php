<?php

namespace App\Http\Requests\Chat;

use Illuminate\Foundation\Http\FormRequest;

/**
 * A chat message: the first of a new conversation, or the next in the one in the `{conversationId}` route segment.
 */
class SendMessageRequest extends FormRequest
{
    public const int MAX_LENGTH = 5000;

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
            'body' => ['required', 'string', 'max:'.self::MAX_LENGTH],
        ];
    }

    public function body(): string
    {
        return $this->validated('body');
    }
}
