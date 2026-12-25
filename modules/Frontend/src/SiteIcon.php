<?php

namespace Modules\Frontend;

use App\Sites\CurrentSite;

/**
 * The icon a browser shows on the tab. It is the site's logo where that is
 * nearly square, and otherwise the first letter of the site's name on the
 * site's color, so a new site has an icon without anyone making one.
 */
final class SiteIcon
{
    /** The square's color on a site that has chosen none, the default theme's link color. */
    private const PLAIN = '#0b5c6b';

    private const WHITE = '#ffffff';

    private const NEAR_BLACK = '#1a1d1f';

    public function __construct(
        private readonly FrontendSettings $settings,
        private readonly CurrentSite $site,
        private readonly SiteLogo $logo,
    ) {}

    /**
     * The tag that names the icon, ready to print inside <head>.
     */
    public function link(): string
    {
        $logo = $this->logo->file($this->site->get()->name);

        if ($logo !== null && $this->isNearlySquare($logo)) {
            return '<link rel="icon" href="'.e($logo->url).'">';
        }

        return '<link rel="icon" type="image/svg+xml" href="data:image/svg+xml,'.rawurlencode($this->drawing()).'">';
    }

    /**
     * Whether the longer side is at most a quarter longer than the shorter. A
     * picture of unknown size, such as an SVG, doesn't count, since a wide one
     * would be a smear at the size of a tab.
     */
    private function isNearlySquare(PresentedFile $logo): bool
    {
        [$width, $height] = [$logo->width, $logo->height];

        return $width !== null && $height !== null && max($width, $height) * 4 <= min($width, $height) * 5;
    }

    private function drawing(): string
    {
        $color = $this->settings->color()->hex ?? self::PLAIN;
        $ink = BrandColor::contrast(self::WHITE, $color) >= BrandColor::contrast(self::NEAR_BLACK, $color) ? self::WHITE : self::NEAR_BLACK;
        $letter = $this->letter();

        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64"><rect width="64" height="64" rx="14" fill="'.$color.'"/>'
            .($letter === '' ? '' : '<text x="32" y="33" font-family="system-ui,sans-serif" font-size="40" font-weight="700" text-anchor="middle" dominant-baseline="central" fill="'.$ink.'">'
                .htmlspecialchars($letter, ENT_XML1 | ENT_QUOTES, 'UTF-8').'</text>')
            .'</svg>';
    }

    /**
     * The first letter or digit of the name, past any bracket or quote it
     * starts with, or an empty string when it has none.
     */
    private function letter(): string
    {
        $start = preg_replace('/^[^\p{L}\p{N}]+/u', '', trim($this->site->get()->name)) ?? '';

        return mb_strtoupper(mb_substr($start, 0, 1));
    }
}
