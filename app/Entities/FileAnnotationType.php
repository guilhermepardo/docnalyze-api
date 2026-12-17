<?php

declare(strict_types=1);

namespace App\Entities;

/**
 * What a {@see FileAnnotation} looks like on the page.
 */
enum FileAnnotationType: string
{
    case Highlight = 'highlight';

    case Underline = 'underline';

    case Strikethrough = 'strikethrough';

    /** A box with the author's own text, instead of a mark on the document's text. */
    case TextBox = 'text_box';
}
