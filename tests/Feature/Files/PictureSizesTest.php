<?php

namespace Tests\Feature\Files;

use App\Files\File;
use App\Files\FileStore;
use App\Files\PictureSizes;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CrossSite;
use Tests\Concerns\FakeUploads;
use Tests\TestCase;

class PictureSizesTest extends TestCase
{
    use CrossSite, FakeUploads, RefreshDatabase;

    private Filesystem $disk;

    protected function setUp(): void
    {
        parent::setUp();

        if (! function_exists('imagecreatetruecolor')) {
            $this->markTestSkipped('GD is not installed.');
        }

        $this->disk = Storage::fake('files');
        $this->asSite($this->defaultSite());
    }

    /** A JPEG of this size with noise in it, so a smaller copy weighs less. */
    private function jpeg(int $width, int $height, ?int $orientation = null): UploadedFile
    {
        $picture = imagecreatetruecolor($width, $height);

        for ($x = 0; $x < $width; $x += 4) {
            for ($y = 0; $y < $height; $y += 4) {
                imagefilledrectangle($picture, $x, $y, $x + 3, $y + 3, ($x * 7919 + $y * 104729) % 0xFFFFFF);
            }
        }

        ob_start();
        imagejpeg($picture, null, 95);
        $bytes = (string) ob_get_clean();

        if ($orientation !== null) {
            $exif = "Exif\0\0MM\0\x2A".pack('N', 8).pack('n', 1).pack('nnNnn', 0x0112, 3, 1, $orientation, 0).pack('N', 0);
            $bytes = "\xFF\xD8\xFF\xE1".pack('n', strlen($exif) + 2).$exif.substr($bytes, 2);
        }

        return $this->upload('oven.jpg', $bytes);
    }

    private function stored(UploadedFile $upload): File
    {
        return app(FileStore::class)->store($upload);
    }

    public function test_a_size_is_made_once_and_kept_upright()
    {
        // Stored 1000 wide, shown 600 wide.
        $file = $this->stored($this->jpeg(1000, 600, orientation: 6));
        $this->assertSame([600, 1000], [$file->width, $file->height]);

        $response = $this->get($file->url().'?width=400')
            ->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg')
            ->assertHeader('ETag', '"'.$file->sha256.'-400"');

        $kept = PictureSizes::keptPaths($file)[0];
        $this->disk->assertExists($kept);
        $this->assertSame([400, 667], array_slice((array) getimagesize($this->disk->path($kept)), 0, 2));
        $this->assertSame($this->disk->size($kept), (int) $response->headers->get('Content-Length'));

        // The kept copy is sent as it is from then on.
        $this->disk->put($kept, 'kept');
        $this->get($file->url().'?width=400')->assertHeader('Content-Length', '4');
    }

    public function test_the_srcset_names_the_smaller_sizes_and_a_modest_original()
    {
        $file = $this->stored($this->jpeg(1000, 600));
        $url = $file->url();

        $this->assertSame("{$url}?width=400 400w, {$url}?width=800 800w, {$url} 1000w", app(PictureSizes::class)->srcset($file));
    }

    public function test_only_the_fixed_widths_are_answered_and_nothing_is_made_for_the_rest()
    {
        $file = $this->stored($this->jpeg(1000, 600));

        foreach (['401', '4000', '0', 'large', '0400', '400.0'] as $width) {
            $this->get($file->url().'?width='.$width)->assertNotFound();
        }

        $this->get($file->url().'?width[]=400')->assertNotFound();
        // Wider than the picture, so the original goes out.
        $this->get($file->url().'?width=1600')->assertOk()->assertHeader('Content-Length', (string) $file->size);

        $this->assertSame([$file->path], $this->disk->allFiles());
    }

    public function test_a_picture_with_too_many_pixels_is_sent_as_it_is()
    {
        config(['files.max_resize_pixels' => 500_000]);
        $file = $this->stored($this->jpeg(1000, 600));

        $this->get($file->url().'?width=400')->assertOk()->assertHeader('Content-Length', (string) $file->size);

        $this->assertSame([$file->path], $this->disk->allFiles());
        $this->assertSame('', app(PictureSizes::class)->srcset($file));
    }

    public function test_a_trashed_file_has_no_sizes_and_purging_removes_them()
    {
        $file = $this->stored($this->jpeg(1000, 600));
        $this->get($file->url().'?width=400')->assertOk();

        app(FileStore::class)->delete($file);
        $this->get($file->url().'?width=400')->assertNotFound();
        $this->get($file->url().'?width=800')->assertNotFound();

        app(FileStore::class)->purge($file);
        $this->assertSame([], $this->disk->allFiles());
    }
}
