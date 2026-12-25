<?php

namespace Modules\Frontend;

use App\Files\FileKind;

/**
 * A file as a theme sees it.
 */
final class PresentedFile
{
    public readonly bool $isImage;

    /**
     * @param  string  $srcset  Smaller copies for an img tag's `srcset`, or "" when there are none. Give the tag `sizes` and the width too, or a small picture is stretched.
     * @param  int|null  $width  In pixels, when the file is a picture whose size is known.
     */
    public function __construct(
        public readonly string $url,
        public readonly string $name,
        public readonly string $mime,
        public readonly string $alt = '',
        public readonly string $srcset = '',
        public readonly ?int $width = null,
        public readonly ?int $height = null,
    ) {
        $this->isImage = FileKind::of($mime) === FileKind::IMAGE;
    }
}
