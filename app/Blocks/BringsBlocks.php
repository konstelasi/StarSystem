<?php

namespace App\Blocks;

/**
 * Something that gives block types. A BlockType gives itself. Another class
 * can give several, such as one for each file it finds.
 */
interface BringsBlocks
{
    /**
     * @return iterable<BlockType>
     */
    public function blocks(): iterable;
}
