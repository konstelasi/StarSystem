<?php

namespace App\Files;

use Closure;

/**
 * Reads and cleans what a camera writes into a JPEG. A phone puts the place a
 * photo was taken into it, and every upload is public.
 *
 * The picture itself is copied byte for byte, never encoded again. EXIF stays,
 * without its location, so the rotation and camera details survive. XMP, IPTC
 * comments and whatever follows the picture (a phone's motion video, a second
 * frame) can all name a place, so they are left out.
 */
final class JpegMetadata
{
    private const CHUNK = 65536;

    private const EXIF = "Exif\0\0";

    /** A camera writes a few dozen. A file with thousands is made to keep the server busy. */
    private const MOST_MARKERS = 5000;

    /** Bytes per value of each TIFF type. */
    private const TYPE_SIZES = [1 => 1, 2 => 1, 3 => 2, 4 => 4, 5 => 8, 6 => 1, 7 => 1, 8 => 2, 9 => 4, 10 => 8, 11 => 4, 12 => 8, 13 => 4];

    private const ORIENTATION = 0x0112;

    private const GPS = 0x8825;

    /** XMP and IPTC blocks that sit inside the EXIF data itself. */
    private const TEXT_BLOCKS = [0x02BC, 0x83BB, 0x8649];

    /** @var resource */
    private $in;

    private string $buffer = '';

    /** The read position in the buffer, so that taking a byte doesn't copy the rest. */
    private int $at = 0;

    private int $markers = 0;

    /** @param resource $in */
    private function __construct($in)
    {
        $this->in = $in;
    }

    /**
     * Writes $source to $target without its location data.
     *
     * @throws FileRejected when the file isn't laid out as a JPEG, so what it
     *                      holds can't be known
     */
    public static function withoutLocation(string $source, string $target): void
    {
        $in = fopen($source, 'rb');
        $out = fopen($target, 'wb');

        if ($in === false || $out === false) {
            throw FileRejected::because('The server couldn\'t read this upload.');
        }

        try {
            (new self($in))->copy($out);
        } finally {
            fclose($in);
            fclose($out);
        }
    }

    /**
     * How the picture has to be turned to stand upright, 1 to 8 as EXIF
     * counts it. 1, also for a file that says nothing, means as stored.
     */
    public static function orientation(string $path): int
    {
        $in = @fopen($path, 'rb');

        if ($in === false) {
            return 1;
        }

        try {
            $reader = new self($in);

            if ($reader->take(2) !== "\xFF\xD8") {
                return 1;
            }

            while (($marker = $reader->marker()) !== null && $marker !== 0xDA && $marker !== 0xD9) {
                $data = $reader->segment($marker);

                if ($marker === 0xE1 && str_starts_with($data, self::EXIF)) {
                    return self::orientationIn(substr($data, 6));
                }
            }

            return 1;
        } catch (FileRejected) {
            return 1;
        } finally {
            fclose($in);
        }
    }

    /** @param resource $out */
    private function copy($out): void
    {
        if ($this->take(2) !== "\xFF\xD8") {
            throw self::damaged();
        }

        fwrite($out, "\xFF\xD8");

        $marker = $this->marker();

        while ($marker !== null && $marker !== 0xD9) {
            $data = $this->segment($marker);
            $kept = $this->kept($marker, $data);

            if ($kept !== null) {
                fwrite($out, "\xFF".chr($marker));

                if (! self::standalone($marker)) {
                    fwrite($out, pack('n', strlen($kept) + 2).$kept);
                }
            }

            // After the header of a scan come the pixels, up to the next marker.
            if ($marker === 0xDA) {
                $this->copyScan($out);
            }

            $marker = $this->marker();
        }

        fwrite($out, "\xFF\xD9");
    }

    /**
     * What to write for a segment, or null to leave it out. Of the
     * application segments only JFIF, EXIF, the colour profile and Adobe's
     * colour note are kept, since any other may hold anything, as a comment
     * may.
     */
    private function kept(int $marker, string $data): ?string
    {
        if ($marker === 0xE1) {
            return str_starts_with($data, self::EXIF) ? self::cleanExif($data) : null;
        }

        if ($marker === 0xE2) {
            return str_starts_with($data, "ICC_PROFILE\0") ? $data : null;
        }

        if (($marker >= 0xE3 && $marker <= 0xEF && $marker !== 0xEE) || $marker === 0xFE) {
            return null;
        }

        return $data;
    }

    /**
     * The EXIF segment with its location blanked out in place, so every other
     * offset in it still points at the same thing. EXIF that can't be followed
     * is replaced by one that holds the rotation alone.
     */
    private static function cleanExif(string $data): ?string
    {
        $tiff = self::blankLocation(substr($data, 6));

        if ($tiff !== null) {
            return self::EXIF.$tiff;
        }

        $orientation = self::orientationIn(substr($data, 6));

        return $orientation === 1
            ? null
            : self::EXIF."MM\0\x2A".pack('N', 8).pack('n', 1).pack('nnNnn', self::ORIENTATION, 3, 1, $orientation, 0).pack('N', 0);
    }

    private static function blankLocation(string $tiff): ?string
    {
        $little = self::byteOrder($tiff);

        if ($little === null) {
            return null;
        }

        $offset = self::long($tiff, 4, $little);
        $seen = [];

        // The first directory describes the picture, the next its thumbnail.
        while ($offset !== null && $offset !== 0 && ! isset($seen[$offset])) {
            $seen[$offset] = true;
            $count = self::short($tiff, $offset, $little);

            if ($count === null || $offset + 2 + 12 * $count + 4 > strlen($tiff)) {
                return null;
            }

            $next = substr($tiff, $offset + 2 + 12 * $count, 4);
            $kept = [];

            for ($i = 0; $i < $count; $i++) {
                $entry = substr($tiff, $offset + 2 + 12 * $i, 12);
                $tag = (int) self::short($entry, 0, $little);

                if ($tag === self::GPS) {
                    $tiff = self::blankDirectory($tiff, (int) self::long($entry, 8, $little), $little);
                } elseif (in_array($tag, self::TEXT_BLOCKS, true)) {
                    $tiff = self::blankValue($tiff, $entry, $little);
                } else {
                    $kept[] = $entry;

                    continue;
                }

                if ($tiff === null) {
                    return null;
                }
            }

            if (count($kept) < $count) {
                $rewritten = pack($little ? 'v' : 'n', count($kept)).implode('', $kept).$next;
                $tiff = substr_replace($tiff, str_pad($rewritten, 2 + 12 * $count + 4, "\0"), $offset, 2 + 12 * $count + 4);
            }

            $offset = self::long($next, 0, $little);
        }

        return $tiff;
    }

    /** Zeroes a directory and every value it points at. */
    private static function blankDirectory(string $tiff, int $offset, bool $little): ?string
    {
        $count = self::short($tiff, $offset, $little);

        if ($offset < 8 || $count === null || $offset + 2 + 12 * $count > strlen($tiff)) {
            return null;
        }

        for ($i = 0; $i < $count; $i++) {
            $tiff = self::blankValue($tiff, substr($tiff, $offset + 2 + 12 * $i, 12), $little);

            if ($tiff === null) {
                return null;
            }
        }

        $length = min(2 + 12 * $count + 4, strlen($tiff) - $offset);

        return substr_replace($tiff, str_repeat("\0", $length), $offset, $length);
    }

    /** Zeroes what an entry points at. A value of 4 bytes or less sits in the entry. */
    private static function blankValue(string $tiff, string $entry, bool $little): ?string
    {
        $length = (self::TYPE_SIZES[(int) self::short($entry, 2, $little)] ?? 1) * (int) self::long($entry, 4, $little);

        if ($length <= 4) {
            return $tiff;
        }

        $at = (int) self::long($entry, 8, $little);

        if ($at < 8 || $at + $length > strlen($tiff)) {
            return null;
        }

        return substr_replace($tiff, str_repeat("\0", $length), $at, $length);
    }

    private static function orientationIn(string $tiff): int
    {
        $little = self::byteOrder($tiff);

        if ($little === null) {
            return 1;
        }

        $offset = (int) self::long($tiff, 4, $little);
        $count = (int) self::short($tiff, $offset, $little);

        for ($i = 0; $i < $count; $i++) {
            $at = $offset + 2 + 12 * $i;

            if (self::short($tiff, $at, $little) === self::ORIENTATION) {
                $value = (int) self::short($tiff, $at + 8, $little);

                return $value >= 1 && $value <= 8 ? $value : 1;
            }
        }

        return 1;
    }

    /** Whether the TIFF data is little-endian, or null when it is neither. */
    private static function byteOrder(string $tiff): ?bool
    {
        return match (substr($tiff, 0, 4)) {
            "II\x2A\0" => true,
            "MM\0\x2A" => false,
            default => null,
        };
    }

    private static function short(string $data, int $at, bool $little): ?int
    {
        $read = $at < 0 || $at + 2 > strlen($data) ? false : unpack($little ? 'v' : 'n', $data, $at);

        return $read === false ? null : $read[1];
    }

    private static function long(string $data, int $at, bool $little): ?int
    {
        $read = $at < 0 || $at + 4 > strlen($data) ? false : unpack($little ? 'V' : 'N', $data, $at);

        return $read === false ? null : $read[1];
    }

    /** The next marker, skipping fill and stray bytes, or null at the end of the file. */
    private function marker(): ?int
    {
        if (++$this->markers > self::MOST_MARKERS) {
            throw self::damaged();
        }

        $this->skip(fn () => strcspn($this->buffer, "\xFF", $this->at));
        $this->skip(fn () => strspn($this->buffer, "\xFF", $this->at));

        $byte = $this->take(1);

        return $byte === '' ? null : ord($byte);
    }

    /**
     * Steps over a run of bytes in one go, reading on while it reaches the end
     * of the buffer.
     *
     * @param  Closure(): int  $run  how long the run is from the read position
     */
    private function skip(Closure $run): void
    {
        do {
            $this->fill(1);
            $this->at += $run();
        } while ($this->at === strlen($this->buffer) && ! feof($this->in));
    }

    private function segment(int $marker): string
    {
        if (self::standalone($marker)) {
            return '';
        }

        $header = $this->take(2);
        $length = (self::short($header, 0, little: false) ?? 1) - 2;
        $data = $length > 0 ? $this->take($length) : '';

        if ($length < 0 || strlen($data) !== $length) {
            throw self::damaged();
        }

        return $data;
    }

    /**
     * Copies pixel data up to the next marker, which stays unread. Inside it
     * FF is followed by 00, or by a restart marker that belongs to the data.
     *
     * @param  resource  $out
     */
    private function copyScan($out): void
    {
        while (true) {
            $this->fill(2);

            if (preg_match('/\xFF[^\x00\xD0-\xD7\xFF]/', $this->buffer, $found, PREG_OFFSET_CAPTURE, $this->at)) {
                fwrite($out, $this->take($found[0][1] - $this->at));

                return;
            }

            $left = strlen($this->buffer) - $this->at;

            if ($left < 2) {
                fwrite($out, $this->take($left));

                return;
            }

            // An FF at the end may be the first half of the next marker.
            fwrite($out, $this->take(str_ends_with($this->buffer, "\xFF") ? $left - 1 : $left));
        }
    }

    private function take(int $length): string
    {
        $this->fill($length);

        $taken = substr($this->buffer, $this->at, $length);
        $this->at += strlen($taken);

        return $taken;
    }

    private function fill(int $length): void
    {
        while (strlen($this->buffer) - $this->at < $length && ! feof($this->in)) {
            $this->buffer = substr($this->buffer, $this->at).fread($this->in, self::CHUNK);
            $this->at = 0;
        }
    }

    private static function standalone(int $marker): bool
    {
        return $marker === 0x01 || ($marker >= 0xD0 && $marker <= 0xD9);
    }

    private static function damaged(): FileRejected
    {
        return FileRejected::because('This JPEG picture is damaged, so its location data can\'t be removed. Save it again in a picture program and upload that.');
    }
}
