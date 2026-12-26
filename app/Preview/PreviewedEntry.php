<?php

namespace App\Preview;

/**
 * The one entry a preview code or token stands for.
 */
final readonly class PreviewedEntry
{
    public function __construct(
        public int $modelId,
        public int $entryId,
    ) {}
}
