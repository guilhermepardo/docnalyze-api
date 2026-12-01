<?php

namespace App\Http\Requests\Files;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Filters for the files the user recently acted on (opened, shared, or had shared with them). With
 * no filters, both the user's own files and files shared with them are listed, in every format,
 * most recent action first, 20 at most.
 */
class RecentFilesRequest extends FormRequest
{
    public const int DEFAULT_LIMIT = 20;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * Accept `format` as a comma-separated list (`?format=pdf,docx`) as well as an array (`?format[]=pdf`).
     */
    protected function prepareForValidation(): void
    {
        if (is_string($this->query('format'))) {
            $this->merge(['format' => array_values(array_filter(array_map('trim', explode(',', $this->query('format'))), fn (string $format): bool => $format !== ''))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'format' => ['sometimes', 'array', 'max:20'],
            'format.*' => ['string', 'max:32'],
            // Only the user's own files, or only files other users shared with them; both when absent.
            'ownership' => ['sometimes', 'string', Rule::in(['own', 'shared'])],
            // By the user's latest action on each file (opened, shared, or shared with them).
            'order' => ['sometimes', 'string', Rule::in(['asc', 'desc'])],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ];
    }

    /**
     * @return list<string> Lowercased formats to keep; empty for every format.
     */
    public function formats(): array
    {
        return array_values(array_unique(array_map('strtolower', $this->validated('format', []))));
    }

    /**
     * @return 'own'|'shared'|null
     */
    public function ownership(): ?string
    {
        return $this->validated('ownership');
    }

    /**
     * @return 'ASC'|'DESC'
     */
    public function direction(): string
    {
        return strtoupper($this->validated('order', 'desc'));
    }

    public function limit(): int
    {
        return (int) $this->validated('limit', self::DEFAULT_LIMIT);
    }
}
