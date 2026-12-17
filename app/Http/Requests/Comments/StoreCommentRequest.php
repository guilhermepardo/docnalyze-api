<?php

namespace App\Http\Requests\Comments;

use App\Entities\FileAnnotationType;
use Illuminate\Validation\Rule;

/**
 * Adds a comment to the file in the `{fileId}` route segment: a reply when it has a `parent_id`, otherwise a main
 * comment. Either can have an annotation.
 */
class StoreCommentRequest extends CommentRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'body' => ['required', 'string', 'max:'.self::MAX_LENGTH],
            'parent_id' => ['nullable', 'uuid'],
            'annotation' => ['nullable', 'array:viewer_id,type,page_index,bounds,text,style'],
            ...($this->hasAnnotation() ? [
                // The ID the PDF viewer gave the annotation.
                'annotation.viewer_id' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_\-]+$/'],
                'annotation.type' => ['required', Rule::enum(FileAnnotationType::class)],
                ...$this->placementRules('required'),
            ] : []),
        ];
    }

    public function hasAnnotation(): bool
    {
        return $this->input('annotation') !== null;
    }
}
