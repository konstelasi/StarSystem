<?php

namespace Modules\Frontend\Blocks;

use Modules\Frontend\PresentedBlock;

/**
 * A block type whose template needs something read from the site, besides the
 * block's own values.
 */
interface AddsValues
{
    /**
     * @return array<string, mixed> Variables for the block's template, by name.
     */
    public function values(PresentedBlock $block): array;
}
