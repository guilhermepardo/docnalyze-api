<?php

namespace App\Http\Requests\Comments;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Changes what a comment or reply says. Its annotation stays as it was made: a request to change it is refused
 * rather than ignored, so that the client does not show a change that was never saved.
 */
class UpdateCommentRequest extends FormRequest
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
            'body' => ['required', 'string', 'max:'.StoreCommentRequest::MAX_LENGTH],
            'annotation' => ['missing'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['annotation.missing' => 'An annotation cannot be changed once it is made.'];
    }
}
