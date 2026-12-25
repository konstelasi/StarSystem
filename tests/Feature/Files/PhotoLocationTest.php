<?php

namespace Tests\Feature\Files;

use App\Files\FileRejected;
use App\Files\FileStore;
use App\Files\JpegMetadata;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CrossSite;
use Tests\Concerns\FakeUploads;
use Tests\TestCase;

class PhotoLocationTest extends TestCase
{
    use CrossSite, FakeUploads, RefreshDatabase;

    private const PIXELS = "\x12\xFF\x00\x34\xFF\xD0\x56";

    private Filesystem $disk;

    protected function setUp(): void
    {
        parent::setUp();

        $this->disk = Storage::fake('files');
        $this->asSite($this->defaultSite());
    }

    private function segment(int $marker, string $data): string
    {
        return "\xFF".chr($marker).pack('n', strlen($data) + 2).$data;
    }

    /** Big-endian EXIF with a quarter turn, a GPS directory and a camera name. */
    private function exif(int $gpsAt = 62): string
    {
        $entry = fn (int $tag, int $type, int $count, string $value) => pack('nnN', $tag, $type, $count).str_pad($value, 4, "\0");

        return "Exif\0\0MM\0\x2A".pack('N', 8)
            .pack('n', 3)
            .$entry(0x010F, 2, 12, pack('N', 50))
            .$entry(0x0112, 3, 1, pack('n', 6))
            .$entry(0x8825, 4, 1, pack('N', $gpsAt))
            .pack('N', 0)
            ."OvenCamera1\0"
            // The GPS directory at 62, its one value at 80.
            .pack('n', 1).$entry(0x0002, 5, 3, pack('N', 80)).pack('N', 0)
            .'SECRET-LATITUDE-24-BYTES';
    }

    /** A JPEG of 4 by 2 pixels as a phone might write it. */
    private function photo(string $exif): string
    {
        return "\xFF\xD8"
            .$this->segment(0xE0, "JFIF\0\x01\x01\0\0\x01\0\x01\0\0")
            .$this->segment(0xE1, $exif)
            .$this->segment(0xE1, "http://ns.adobe.com/xap/1.0/\0<exif:GPSLatitude>SECRET-XMP</exif:GPSLatitude>")
            .$this->segment(0xED, "Photoshop 3.0\0SECRET-CITY")
            .$this->segment(0xE2, "ICC_PROFILE\0COLOURS")
            .$this->segment(0xFE, 'SECRET-COMMENT')
            .$this->segment(0xC0, "\x08".pack('nn', 2, 4)."\x01\x01\x11\0")
            .$this->segment(0xDA, "\x01\x01\0\0\x3F\0")
            .self::PIXELS
            ."\xFF\xD9"
            .'SECRET-MOTION-VIDEO';
    }

    public function test_an_uploaded_photo_loses_its_location_and_keeps_its_rotation()
    {
        $file = app(FileStore::class)->store($this->upload('oven.jpg', $this->photo($this->exif())));
        $stored = (string) $this->disk->get($file->path);

        $this->assertStringNotContainsString('SECRET', $stored);
        $this->assertStringContainsString('OvenCamera1', $stored);
        $this->assertStringContainsString('ICC_PROFILE', $stored);
        $this->assertStringContainsString(self::PIXELS."\xFF\xD9", $stored);
        $this->assertStringEndsWith("\xFF\xD9", $stored);
        $this->assertSame(6, JpegMetadata::orientation($this->disk->path($file->path)));

        // Shown on its side, so 4 by 2 reads as 2 by 4.
        $this->assertSame([2, 4], [$file->width, $file->height]);
        $this->assertSame(strlen($stored), $file->size);
        $this->assertSame(hash('sha256', $stored), $file->sha256);
    }

    public function test_exif_that_cannot_be_followed_is_cut_down_to_the_rotation()
    {
        $file = app(FileStore::class)->store($this->upload('oven.jpg', $this->photo($this->exif(gpsAt: 5000))));
        $stored = (string) $this->disk->get($file->path);

        $this->assertStringNotContainsString('SECRET', $stored);
        $this->assertStringNotContainsString('OvenCamera1', $stored);
        $this->assertSame(6, JpegMetadata::orientation($this->disk->path($file->path)));
    }

    public function test_a_jpeg_that_cannot_be_read_is_refused()
    {
        $this->expectException(FileRejected::class);
        $this->expectExceptionMessage('damaged');

        app(FileStore::class)->store($this->upload('oven.jpg', "\xFF\xD8\xFF\xE1\xFF\xFFshort"));
    }

    /** Cleans $bytes and returns what comes out. */
    private function cleaned(string $bytes): string
    {
        $this->disk->put('in.jpg', $bytes);
        JpegMetadata::withoutLocation($this->disk->path('in.jpg'), $this->disk->path('out.jpg'));

        return (string) $this->disk->get('out.jpg');
    }

    public function test_a_jpeg_made_of_thousands_of_segments_is_refused()
    {
        $this->expectException(FileRejected::class);

        $this->cleaned("\xFF\xD8".str_repeat($this->segment(0xFE, ''), 6000)."\xFF\xD9");
    }

    public function test_pixel_data_full_of_ff_bytes_is_copied_as_it_is_and_quickly()
    {
        // The odd byte puts an FF at the end of one read and its pair in the next.
        $pixels = 'x'.str_repeat("\xFF\x00", 524288).str_repeat("\xFF\xD0", 8);
        $photo = "\xFF\xD8".$this->segment(0xDA, "\x01\x01\0\0\x3F\0").$pixels."\xFF\xD9";

        $started = microtime(true);
        $cleaned = $this->cleaned($photo);

        $this->assertSame($photo, $cleaned);
        $this->assertLessThan(2.0, microtime(true) - $started);
    }

    public function test_stray_and_fill_bytes_between_segments_are_dropped()
    {
        $table = $this->segment(0xC4, 'TABLE');

        $this->assertSame(
            "\xFF\xD8".$table."\xFF\xD9",
            $this->cleaned("\xFF\xD8".str_repeat("\0", 200000).str_repeat("\xFF", 200000).substr($table, 1)."\xFF\xD9"),
        );
    }
}
