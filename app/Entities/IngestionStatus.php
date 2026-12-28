<?php

declare(strict_types=1);

namespace App\Entities;

/**
 * Whether the text of a {@see File} is indexed in docnalyze-rag, to be searched.
 */
enum IngestionStatus: string
{
    /** Waiting for its queued job, or being indexed by it. */
    case Pending = 'pending';

    case Indexed = 'indexed';

    /** Nothing to index, such as a scanned PDF. */
    case NoText = 'no_text';

    case Failed = 'failed';
}
