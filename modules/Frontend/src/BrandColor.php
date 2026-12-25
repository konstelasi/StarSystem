<?php

namespace Modules\Frontend;

/**
 * The site's one color, as a theme gets it. Printed, it is the color as the
 * owner chose it. A theme that writes text in it, or on it, asks on() for a
 * shade that can be read against its own background.
 */
final class BrandColor
{
    public const PATTERN = '/^#[0-9a-f]{6}$/i';

    /** The contrast that body text needs to be readable, from WCAG. */
    private const READABLE = 4.5;

    private function __construct(public readonly string $hex) {}

    /**
     * Null for anything but "#rrggbb", so only that can reach a stylesheet.
     */
    public static function from(mixed $value): ?self
    {
        return is_string($value) && preg_match(self::PATTERN, $value) === 1 ? new self(strtolower($value)) : null;
    }

    /**
     * The color itself where it stands out enough from the background, else
     * the nearest darker or lighter shade of it that does.
     *
     * @param  string  $background  As "#rrggbb".
     */
    public function on(string $background): string
    {
        if (preg_match(self::PATTERN, $background) !== 1 || self::contrast($this->hex, $background) >= self::READABLE) {
            return $this->hex;
        }

        // Black or white, whichever is further from the background, always
        // gets there.
        $end = self::contrast('#000000', $background) > self::contrast('#ffffff', $background) ? 0 : 255;

        for ($step = 1; $step < 100; $step++) {
            $shade = '#'.implode('', array_map(
                fn (int $channel) => sprintf('%02x', (int) round($channel + ($end - $channel) * $step / 100)),
                self::channels($this->hex),
            ));

            if (self::contrast($shade, $background) >= self::READABLE) {
                return $shade;
            }
        }

        return $end === 0 ? '#000000' : '#ffffff';
    }

    /**
     * The contrast ratio of two colors, from 1 to 21, as WCAG defines it.
     */
    public static function contrast(string $one, string $other): float
    {
        [$low, $high] = [self::luminance($one), self::luminance($other)];

        return (max($low, $high) + 0.05) / (min($low, $high) + 0.05);
    }

    public function __toString(): string
    {
        return $this->hex;
    }

    private static function luminance(string $hex): float
    {
        [$red, $green, $blue] = array_map(function (int $channel) {
            $share = $channel / 255;

            return $share <= 0.04045 ? $share / 12.92 : (($share + 0.055) / 1.055) ** 2.4;
        }, self::channels($hex));

        return 0.2126 * $red + 0.7152 * $green + 0.0722 * $blue;
    }

    /**
     * @return array{int, int, int}
     */
    private static function channels(string $hex): array
    {
        return [(int) hexdec(substr($hex, 1, 2)), (int) hexdec(substr($hex, 3, 2)), (int) hexdec(substr($hex, 5, 2))];
    }
}
