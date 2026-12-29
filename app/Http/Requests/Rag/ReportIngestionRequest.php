<?php

namespace App\Http\Requests\Rag;

use App\Entities\IngestionStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * How docnalyze-rag's ingestion of the file in the `{fileId}` route segment ended.
 */
class ReportIngestionRequest extends FormRequest
{
    /** The length of the column it is saved in. */
    private const int MAX_ERROR_LENGTH = 255;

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
            'status' => ['required', Rule::enum(IngestionStatus::class)->except([IngestionStatus::Pending])],
            // Why it failed. A long one is cut instead of refused, so the result is never lost over it.
            'error' => ['exclude_unless:status,failed', 'required', 'string'],
        ];
    }

    public function status(): IngestionStatus
    {
        return IngestionStatus::from($this->validated('status'));
    }

    public function error(): ?string
    {
        $error = $this->validated('error');

        return $error === null ? null : mb_substr($error, 0, self::MAX_ERROR_LENGTH);
    }
}
