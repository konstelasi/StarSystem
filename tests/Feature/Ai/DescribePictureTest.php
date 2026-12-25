<?php

namespace Tests\Feature\Ai;

use App\Access\SiteAccess;
use App\Files\File;
use App\Files\FileStore;
use App\Models\Role;
use App\Models\SiteUser;
use App\Models\User;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\CrossSite;
use Tests\Concerns\FakesAiProvider;
use Tests\Concerns\FakeUploads;
use Tests\TestCase;

class DescribePictureTest extends TestCase
{
    use CrossSite, FakesAiProvider, FakeUploads, RefreshDatabase;

    private Filesystem $disk;

    protected function setUp(): void
    {
        parent::setUp();

        $this->disk = Storage::fake('files');
        $this->asSite($this->defaultSite());
        $this->as(Role::EDITOR);
    }

    private function as(string $role): static
    {
        $user = User::factory()->create();
        SiteUser::query()->where('user_id', $user->id)->update(['role_id' => Role::builtIn($role)->id]);
        app(SiteAccess::class)->forget();

        return $this->actingAs($user);
    }

    private function ask(File $file): TestResponse
    {
        return $this->postJson(route('admin.ai.help.picture', $file->uuid));
    }

    public function test_the_picture_is_sent_and_its_description_is_not_saved()
    {
        $file = app(FileStore::class)->store($this->png(), '');
        $this->connectAi();
        Http::fake(['*' => $this->anthropicAnswer(['text' => "A red  door.\n"])]);

        $this->ask($file)->assertOk()->assertExactJson(['text' => 'A red door.']);

        $image = collect($this->sentToAi()['messages'][0]['content'])->firstWhere('type', 'image');
        $this->assertSame('image/png', $image['source']['media_type']);
        $this->assertSame($this->pngBytes(), base64_decode($image['source']['data']));
        $this->assertNull($file->refresh()->alt);
    }

    public function test_a_compatible_server_gets_the_picture_too()
    {
        $file = app(FileStore::class)->store($this->png(), '');
        $this->connectCompatible();
        Http::fake(['*' => $this->compatibleAnswer(['text' => 'A red door.'])]);

        $this->ask($file)->assertOk();

        $this->assertStringContainsString(base64_encode($this->pngBytes()), str_replace('\/', '/', $this->sentToAi()->body()));
    }

    public function test_a_large_picture_is_sent_as_a_smaller_copy()
    {
        if (! function_exists('imagecreatefromstring')) {
            $this->markTestSkipped('This server has no GD.');
        }

        // Noise doesn't compress, so this is about 1.8 MB.
        $rows = '';
        for ($y = 0; $y < 300; $y++) {
            $rows .= "\0".random_bytes(2000 * 3);
        }
        $chunk = fn (string $type, string $data) => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
        $png = "\x89PNG\r\n\x1a\n".$chunk('IHDR', pack('NNC5', 2000, 300, 8, 2, 0, 0, 0)).$chunk('IDAT', (string) gzcompress($rows, 1)).$chunk('IEND', '');

        $file = app(FileStore::class)->store($this->upload('noise.png', $png), '');
        $this->connectAi();
        Http::fake(['*' => $this->anthropicAnswer(['text' => 'Coloured noise.'])]);

        $this->ask($file)->assertOk();

        $source = collect($this->sentToAi()['messages'][0]['content'])->firstWhere('type', 'image')['source'];
        $sent = (string) base64_decode($source['data']);
        $this->assertSame('image/jpeg', $source['media_type']);
        $this->assertSame(1568, getimagesizefromstring($sent)[0] ?? null);
        $this->assertLessThan(strlen($png), strlen($sent));
    }

    public function test_a_picture_too_large_for_the_memory_is_refused_before_it_is_read()
    {
        $file = app(FileStore::class)->store($this->png(), '');
        $file->forceFill(['size' => 10 * 1024 ** 3])->save();
        $this->connectAi();
        Http::fake(['*' => $this->anthropicAnswer(['text' => 'A red door.'])]);

        // The answer must not depend on the limit of whoever runs the tests.
        $limit = (string) ini_set('memory_limit', (string) (memory_get_usage(true) + 512 * 1024 ** 2));

        try {
            $response = $this->ask($file);
        } finally {
            ini_set('memory_limit', $limit);
        }

        $response->assertUnprocessable()->assertJsonPath('message', 'This picture is too large to send, and this server can\'t make it smaller. Upload a smaller copy to have it described.');
        Http::assertNothingSent();
    }

    public function test_only_a_picture_that_is_there_is_sent()
    {
        $pdf = app(FileStore::class)->store($this->pdf(), '');
        $png = app(FileStore::class)->store($this->png(), '');
        $this->disk->delete($png->path);
        $this->connectAi();
        Http::fake();

        $this->ask($pdf)->assertUnprocessable()->assertJsonPath('message', 'Only a JPEG, PNG, GIF or WebP picture can be described.');
        $this->ask($png)->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_a_viewer_and_another_site_cannot_ask()
    {
        $file = app(FileStore::class)->store($this->png(), '');
        $this->asSite($this->makeSite('other.example.com'));
        $theirs = app(FileStore::class)->store($this->png(), '');
        $this->asSite($this->defaultSite());
        $this->connectAi();
        Http::fake();

        $this->ask($theirs)->assertNotFound();
        $this->as(Role::VIEWER)->ask($file)->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_a_refusal_gives_a_plain_message()
    {
        $file = app(FileStore::class)->store($this->png(), '');
        $this->connectAi();
        Http::fake(['*' => $this->anthropicAnswer('', 'refusal')]);

        $this->ask($file)->assertUnprocessable()->assertJsonStructure(['message']);
    }
}
