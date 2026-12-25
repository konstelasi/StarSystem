<?php

namespace App\Files;

use GdImage;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Smaller copies of a picture, so a phone doesn't download a camera's full
 * photo. Each is made on its first request and kept beside the original.
 *
 * Visitors cause the work, so it is bounded. There are three fixed widths, a
 * picture too large for this host's memory is left alone, and a copy that
 * comes out heavier than its original is thrown away.
 */
class PictureSizes
{
    public const WIDTHS = [400, 800, 1600];

    /** How each kind is read and written. GIF is left out, since GD keeps one frame of it. */
    private const CODECS = [
        'image/jpeg' => ['imagecreatefromjpeg', 'imagejpeg', 82],
        'image/png' => ['imagecreatefrompng', 'imagepng', 6],
        'image/webp' => ['imagecreatefromwebp', 'imagewebp', 82],
    ];

    public function __construct(private readonly FileStore $store) {}

    /**
     * The `srcset` of an img tag for this file, or "" when the original is
     * all there is.
     */
    public function srcset(File $file): string
    {
        if (! $this->resizable($file)) {
            return '';
        }

        $sources = [];

        foreach (self::WIDTHS as $width) {
            if ($width < $file->width) {
                $sources[] = $this->url($file, $width)." {$width}w";
            }
        }

        if ($sources === []) {
            return '';
        }

        // A very wide original stays out, or a sharp screen would fetch all of it.
        if ($file->width <= max(self::WIDTHS)) {
            $sources[] = $file->url()." {$file->width}w";
        }

        return implode(', ', $sources);
    }

    /** The address of one size. Where there is none, it serves the original. */
    public function url(File $file, int $width): string
    {
        return $file->url().'?width='.$width;
    }

    /**
     * The full path of the kept copy, made now if need be. Null means the
     * original is to be sent.
     */
    public function path(File $file, int $width): ?string
    {
        if (! in_array($width, self::WIDTHS, true) || ! $this->resizable($file) || $width >= $file->width) {
            return null;
        }

        $target = $this->store->disk()->path(self::kept($file, $width));

        if (! is_file($target)) {
            try {
                // One request makes it while the others wait, so a busy page
                // doesn't decode the same photo many times over.
                Cache::lock("picture-size:{$file->id}:{$width}", 60)->block(15, function () use ($file, $width, $target) {
                    clearstatcache(true, $target);

                    if (! is_file($target)) {
                        $this->make($file, $width, $target);
                    }
                });
            } catch (LockTimeoutException) {
                return null;
            }

            clearstatcache(true, $target);
        }

        // An empty file marks a size that isn't worth making.
        return is_file($target) && filesize($target) > 0 ? $target : null;
    }

    /**
     * Where the copies of a file are kept, on the files disk.
     *
     * @return list<string>
     */
    public static function keptPaths(File $file): array
    {
        return array_map(fn (int $width) => self::kept($file, $width), self::WIDTHS);
    }

    private static function kept(File $file, int $width): string
    {
        $extension = pathinfo($file->path, PATHINFO_EXTENSION);

        return substr($file->path, 0, -strlen($extension) - 1).".w{$width}.{$extension}";
    }

    private function resizable(File $file): bool
    {
        $codec = self::CODECS[$file->mime] ?? null;

        return $codec !== null
            && function_exists($codec[0])
            && function_exists($codec[1])
            && $file->width !== null
            && $file->height !== null
            && $file->width * $file->height <= config()->integer('files.max_resize_pixels');
    }

    private function make(File $file, int $width, string $target): void
    {
        $source = $this->store->absolutePath($file);
        $size = @getimagesize($source);

        // Read again from the bytes, which are what gets decoded.
        if ($size === false || config()->integer('files.max_resize_pixels') < $size[0] * $size[1] || ! $this->fits($size[0] * $size[1])) {
            return;
        }

        // GD keeps one frame, so a moving PNG stays as it is.
        if ($file->mime === 'image/png' && str_contains((string) file_get_contents($source, length: 65536), 'acTL')) {
            file_put_contents($target, '');

            return;
        }

        $temporary = $target.'.'.bin2hex(random_bytes(6));

        try {
            $this->resize($file->mime, $source, $width, $temporary);

            if (filesize($temporary) >= filesize($source)) {
                file_put_contents($temporary, '');
            }

            rename($temporary, $target);
        } catch (Throwable $e) {
            report($e);
            @unlink($temporary);
            // Marked, or every visit would try the same picture again.
            @file_put_contents($target, '');
        }
    }

    /**
     * Whether decoding that many pixels stays inside PHP's memory limit,
     * counted at 5 bytes a pixel for the picture and its two smaller copies.
     * Running out can't be caught, so it is asked beforehand.
     */
    private function fits(int $pixels): bool
    {
        $limit = UploadLimits::parseIniSize(ini_get('memory_limit'));

        $needed = $pixels * 5 + 2 * max(self::WIDTHS) ** 2 * 5 + 8 * 1024 * 1024;

        return $limit === 0 || memory_get_usage() + $needed < $limit;
    }

    private function resize(string $mime, string $source, int $width, string $target): void
    {
        [$read, $write, $quality] = self::CODECS[$mime];

        /** @var GdImage|false $picture */
        $picture = $read($source);

        if ($picture === false) {
            throw FileRejected::because('This picture couldn\'t be read.');
        }

        imagepalettetotruecolor($picture);

        // The copy loses the EXIF note that says how to turn the picture, so
        // it is turned here, after shrinking.
        $orientation = $mime === 'image/jpeg' ? JpegMetadata::orientation($source) : 1;
        $sideways = $orientation >= 5;
        [$fromWidth, $fromHeight] = [imagesx($picture), imagesy($picture)];
        $scale = $width / ($sideways ? $fromHeight : $fromWidth);
        $toWidth = max(1, (int) round($fromWidth * $scale));
        $toHeight = max(1, (int) round($fromHeight * $scale));

        $small = imagecreatetruecolor($toWidth, $toHeight);
        imagealphablending($small, false);
        imagesavealpha($small, true);
        imagecopyresampled($small, $picture, 0, 0, 0, 0, $toWidth, $toHeight, $fromWidth, $fromHeight);
        unset($picture);

        $small = $this->upright($small, $orientation);

        if (! $write($small, $target, $quality)) {
            throw FileRejected::because('The smaller picture couldn\'t be saved.');
        }
    }

    private function upright(GdImage $picture, int $orientation): GdImage
    {
        // imagerotate turns anticlockwise.
        $degrees = [3 => 180, 4 => 180, 5 => 270, 6 => 270, 7 => 90, 8 => 90][$orientation] ?? 0;

        if ($degrees !== 0) {
            $picture = imagerotate($picture, $degrees, 0) ?: $picture;
        }

        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($picture, IMG_FLIP_HORIZONTAL);
        }

        imagesavealpha($picture, true);

        return $picture;
    }
}
