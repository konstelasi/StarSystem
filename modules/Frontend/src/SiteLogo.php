<?php

namespace Modules\Frontend;

use App\Files\File;
use App\Files\FileKind;

/**
 * The picture the owner chose as the site's logo. It is kept as a file id, so
 * a logo whose file is in the trash is simply not shown, and comes back when
 * the file is restored.
 */
final class SiteLogo
{
    public function __construct(
        private readonly FrontendSettings $settings,
        private readonly EntryPresenter $presenter,
    ) {}

    /**
     * The logo as a theme sees it, with the site's name as its alternative
     * text, or null when there is none to show.
     */
    public function file(string $siteName): ?PresentedFile
    {
        $uuid = $this->settings->logo();
        // File sees the current site only, and leaves out the trash.
        $file = $uuid === null ? null : File::query()->where('uuid', $uuid)->first();

        return $file === null || ! self::isPicture($file) ? null : $this->presenter->presentFile($file, $siteName);
    }

    public static function isPicture(File $file): bool
    {
        return $file->kind() === FileKind::IMAGE;
    }
}
