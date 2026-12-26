<?php

namespace App\Http\Requests\Comments;

use App\Entities\FileAnnotationType;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Adds a comment to the file in the `{fileId}` route segment: a reply when it has a `parent_id`, otherwise a main
 * comment. Either can have an annotation.
 */
class StoreCommentRequest extends FormRequest
{
    public const int MAX_LENGTH = 5000;

    /** Text marks have about one rectangle per word. */
    private const int MAX_BOUNDS = 2000;

    /** Hex, or the rgb()/rgba() the viewer's colour picker can give. */
    private const string COLOR_PATTERN = '/^(#[0-9a-f]{3,8}|rgba?\([\d\s.,%]{1,40}\)|transparent)$/i';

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
            'parent_id' => ['nullable', 'uuid'],
            'annotation' => ['nullable', 'array:viewer_id,type,page_index,bounds,text,style'],
            ...($this->hasAnnotation() ? [
                // The ID the PDF viewer gave the annotation.
                'annotation.viewer_id' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_\-]+$/'],
                'annotation.type' => ['required', Rule::enum(FileAnnotationType::class)],
                ...$this->placementRules(),
            ] : []),
        ];
    }

    public function hasAnnotation(): bool
    {
        return $this->input('annotation') !== null;
    }

    /**
     * @return array<string, mixed>
     */
    private function placementRules(): array
    {
        $color = ['string', 'regex:'.self::COLOR_PATTERN];

        return [
            'annotation.page_index' => ['required', 'integer', 'min:0', 'max:100000'],
            'annotation.bounds' => ['required', 'array', 'list', 'min:1', 'max:'.self::MAX_BOUNDS, $this->validBounds(...)],
            // Empty when the viewer finds no text under the mark.
            'annotation.text' => ['present', 'nullable', 'string', 'max:10000'],
            'annotation.style' => ['required', 'array:color,opacity,rotation,font_size,font_family,font_color,fill_color,border_color,border_width,text_align'],
            'annotation.style.color' => $color,
            'annotation.style.opacity' => ['numeric', 'between:0,1'],
            'annotation.style.rotation' => ['numeric', 'between:-360,360'],
            'annotation.style.font_size' => ['numeric', 'between:1,500'],
            'annotation.style.font_family' => ['string', 'max:64', 'regex:/^[\w \-]+$/'],
            'annotation.style.font_color' => $color,
            'annotation.style.fill_color' => $color,
            'annotation.style.border_color' => $color,
            'annotation.style.border_width' => ['numeric', 'between:0,100'],
            'annotation.style.text_align' => ['string', 'in:Left,Right,Center,Justify'],
        ];
    }

    /**
     * @return list<array{x: float, y: float, width: float, height: float}>
     */
    public function bounds(): array
    {
        return array_map(fn (array $rectangle): array => [
            'x' => (float) $rectangle['x'],
            'y' => (float) $rectangle['y'],
            'width' => (float) $rectangle['width'],
            'height' => (float) $rectangle['height'],
        ], $this->validated('annotation.bounds'));
    }

    /** One rule for the whole list: `annotation.bounds.*.x` rules are slow on thousands of values. */
    private function validBounds(string $attribute, mixed $value, Closure $fail): void
    {
        foreach (is_array($value) ? $value : [] as $rectangle) {
            foreach (['x', 'y', 'width', 'height'] as $key) {
                $number = is_array($rectangle) ? ($rectangle[$key] ?? null) : null;

                if ((! is_int($number) && ! is_float($number)) || abs($number) > 100000 || (in_array($key, ['width', 'height'], true) && $number <= 0)) {
                    $fail('Each of the bounds needs a numeric x and y, and a width and height above 0.');

                    return;
                }
            }
        }
    }
}
