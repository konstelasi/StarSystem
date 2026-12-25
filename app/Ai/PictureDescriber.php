<?php

namespace App\Ai;

use App\Files\File;
use App\Files\FileStore;
use App\Sites\CurrentSite;
use GdImage;
use Illuminate\Support\Str;

/**
 * Suggests alternative text for a picture in the media library, which is
 * what a screen reader says aloud in the picture's place.
 */
class PictureDescriber
{
    public const MIMES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

    /** A picture up to this size goes as it is. */
    private const SMALL_ENOUGH = 1_500_000;

    /** The most to send when the server can't make a picture smaller. */
    private const LARGEST = 3_500_000;

    private const LONGEST_SIDE = 1568;

    /** What the file's alternative text can hold. */
    private const MOST_CHARACTERS = 1000;

    public function __construct(
        private readonly Assistant $assistant,
        private readonly FileStore $store,
        private readonly CurrentSite $site,
    ) {}

    /**
     * @throws AiException
     */
    public function describe(File $file): string
    {
        $prompt = new Prompt(
            'Write alternative text for the picture, for a person who can\'t see it. Say what matters in it in one sentence of at most 140 characters. '
                .'If the picture is mostly words, give the words. Don\'t start with "Picture of" or "Image of". Don\'t guess who a person is. '
                .'Write in the language whose code is in "language". Put only the finished sentence in "text".',
            ['language' => $this->site->get()->locale],
            Prompt::textSchema(),
            4000,
            $this->picture($file),
        );

        return trim(mb_substr(Str::squish($this->assistant->text($prompt)), 0, self::MOST_CHARACTERS));
    }

    /**
     * @throws AiException
     */
    private function picture(File $file): Picture
    {
        if (! in_array($file->mime, self::MIMES, true)) {
            throw AiException::because('Only a JPEG, PNG, GIF or WebP picture can be described.');
        }

        // Reading a file the memory has no room for ends the request with no message.
        if ($file->size > self::LARGEST && ! $this->fits((int) $file->width, (int) $file->height, $file->size)) {
            throw $this->tooLarge();
        }

        $bytes = $this->store->exists($file) ? $this->store->disk()->get($file->path) : null;

        if ($bytes === null || $bytes === '') {
            throw AiException::because('The file is missing from the server, so it can\'t be described.');
        }

        if (strlen($bytes) <= self::SMALL_ENOUGH) {
            return new Picture($file->mime, $bytes);
        }

        $smaller = $this->smaller($bytes, (int) $file->width, (int) $file->height);

        if ($smaller !== null) {
            return new Picture('image/jpeg', $smaller);
        }

        if (strlen($bytes) <= self::LARGEST) {
            return new Picture($file->mime, $bytes);
        }

        throw $this->tooLarge();
    }

    private function tooLarge(): AiException
    {
        return AiException::because('This picture is too large to send, and this server can\'t make it smaller. Upload a smaller copy to have it described.');
    }

    /**
     * A smaller JPEG copy, or null where the server has no GD or too little
     * memory. Running out of memory ends the request with no message, so it
     * is worked out first.
     */
    private function smaller(string $bytes, int $width, int $height): ?string
    {
        if (! function_exists('imagecreatefromstring') || $width < 1 || $height < 1) {
            return null;
        }

        if (! $this->fits($width, $height)) {
            return null;
        }

        $image = @imagecreatefromstring($bytes);

        if ($image === false) {
            return null;
        }

        $scale = min(1, self::LONGEST_SIDE / max($width, $height));
        $scaled = imagescale($image, max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale)));

        if (! $scaled instanceof GdImage) {
            return null;
        }

        ob_start();
        $written = imagejpeg($scaled, null, 80);
        $jpeg = (string) ob_get_clean();

        return $written && $jpeg !== '' ? $jpeg : null;
    }

    /**
     * Whether the memory limit leaves room to open a picture of this size,
     * with $more bytes still to be read into it.
     */
    private function fits(int $width, int $height, int $more = 0): bool
    {
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));

        // GD keeps about 5 bytes for each pixel, and the scaled copy comes on top.
        return $limit <= 0 || memory_get_usage(true) + $more + $width * $height * 5 + 24_000_000 <= $limit;
    }
}
