<?php

namespace App\Http\Requests\Comments;

/**
 * Changes what a comment or reply says, or moves, resizes, retypes or restyles the comment's annotation; what is
 * left out keeps its value.
 */
class UpdateCommentRequest extends CommentRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'body' => ['required_without:annotation', 'string', 'max:'.self::MAX_LENGTH],
            'annotation' => ['sometimes', 'required', 'array:page_index,bounds,text,style'],
            ...$this->placementRules('sometimes'),
        ];
    }
}
