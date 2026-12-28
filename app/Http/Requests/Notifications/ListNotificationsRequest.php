<?php

namespace App\Http\Requests\Notifications;

use Illuminate\Foundation\Http\FormRequest;

/**
 * One page of the user's notifications: the latest ones, or the ones older than `before`.
 */
class ListNotificationsRequest extends FormRequest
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
            // The ID of the last notification of the page before. It may have been deleted since.
            'before' => ['sometimes', 'uuid'],
        ];
    }

    public function before(): ?string
    {
        $before = $this->validated('before');

        return $before === null ? null : strtolower($before);
    }
}
