<?php

namespace Tests\Feature\Api;

use App\Access\Ability;
use App\Files\File;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\CrossSite;
use Tests\Concerns\MakesApiKeys;
use Tests\TestCase;

class ApiFilesTest extends TestCase
{
    use CrossSite, MakesApiKeys, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->asSite($this->defaultSite());
        Storage::fake(config()->string('files.disk'));
    }

    /**
     * @return array<string, string>
     */
    private function as(string ...$abilities): array
    {
        return ['Authorization' => 'Bearer '.$this->token($this->person([Ability::MEDIA_VIEW, Ability::MEDIA_UPLOAD]), $abilities, name: Str::random(8))];
    }

    private function file(string $name, string $mime = 'image/jpeg', string $folder = ''): File
    {
        return File::create(['folder' => $folder, 'original_name' => $name, 'path' => "1/{$name}", 'mime' => $mime, 'size' => 182044, 'sha256' => str_repeat('a', 64), 'width' => 1600, 'height' => 1067, 'alt' => 'Bread in a stone oven']);
    }

    public function test_files_are_listed_and_read_by_a_key_that_may()
    {
        $oven = $this->file('oven.jpg', folder: '2026/shop');
        $menu = $this->file('menu.pdf', 'application/pdf');
        $sign = $this->file('sign.png', 'image/png');
        $gone = $this->file('gone.png', 'image/png');
        $gone->delete();
        $see = $this->as(Ability::MEDIA_VIEW);

        $this->get('/api/v1/files')->assertUnauthorized()->assertJsonPath('code', 'key_required');
        $this->get('/api/v1/files', $this->as(Ability::MEDIA_UPLOAD))->assertForbidden()->assertJsonPath('details', ['permission' => 'see_files']);

        $this->get("/api/v1/files/{$oven->uuid}", $see)->assertOk()->assertExactJson(['data' => [
            'id' => $oven->uuid, 'name' => 'oven.jpg', 'url' => $oven->url(), 'mime' => 'image/jpeg', 'size' => 182044, 'width' => 1600, 'height' => 1067,
            'alt' => 'Bread in a stone oven', 'kind' => 'image', 'folder' => '2026/shop', 'created_at' => $oven->created_at->utc()->format('Y-m-d\TH:i:s\Z'),
        ]]);

        foreach ([$gone->uuid, 'nothing'] as $id) {
            $this->get("/api/v1/files/{$id}", $see)->assertNotFound()->assertJsonPath('code', 'file_not_found');
        }

        $names = fn (string $query) => $this->get("/api/v1/files?{$query}", $see)->assertOk()->json('data.*.name');
        $this->assertSame(['sign.png', 'menu.pdf', 'oven.jpg'], $names(''));
        $this->assertSame(['oven.jpg'], $names('folder=2026/shop'));
        $this->assertSame(['sign.png', 'menu.pdf'], $names('folder='));
        $this->assertSame(['sign.png', 'oven.jpg'], $names('kind=image'));

        // A page goes on after its last file, even when that one is deleted.
        $first = $this->get('/api/v1/files?limit=1', $see);
        $sign->delete();
        $second = $this->get('/api/v1/files?limit=1&cursor='.$first->json('next_cursor'), $see);
        $this->assertSame([$menu->uuid], $second->json('data.*.id'));
        $this->assertNull($this->get('/api/v1/files?cursor='.$second->json('next_cursor'), $see)->assertOk()->json('next_cursor'));
        $this->get('/api/v1/files?kind=image&cursor='.$first->json('next_cursor'), $see)->assertStatus(400)->assertJsonPath('code', 'cursor_invalid');

        foreach (['kind=picture' => 'kind', 'folder=../x' => 'folder', 'q=oven' => 'q', 'limit=0' => 'limit'] as $query => $name) {
            $this->get("/api/v1/files?{$query}", $see)->assertStatus(400)->assertJsonPath('code', 'query_invalid')->assertJsonPath('pointer', "/query/{$name}");
        }

        // Another site's key sees none of it.
        $this->asSite($this->makeSite('other.test'));
        config(['starsystem.multisite' => true]);
        $other = $this->as(Ability::MEDIA_VIEW);
        $this->get('http://other.test/api/v1/files', $other)->assertOk()->assertJsonPath('data', []);
        $this->get("http://other.test/api/v1/files/{$oven->uuid}", $other)->assertNotFound();
    }

    public function test_the_alt_text_is_set_by_a_key_that_may()
    {
        $oven = $this->file('oven.jpg');
        $gone = $this->file('gone.jpg');
        $gone->delete();
        $key = ['Authorization' => 'Bearer '.$this->token($this->person([Ability::MEDIA_UPDATE]), [Ability::MEDIA_UPDATE])];
        $send = fn (array $body, ?string $id = null, ?array $as = null) => $this->patchJson('/api/v1/files/'.($id ?? $oven->uuid), $body, $as ?? $key);

        $this->patchJson("/api/v1/files/{$oven->uuid}", ['alt' => 'x'])->assertUnauthorized();
        $send(['alt' => 'x'], as: $this->as(Ability::MEDIA_VIEW, Ability::MEDIA_UPLOAD))->assertForbidden()->assertJsonPath('details', ['permission' => 'edit_files']);

        $send(['alt' => '  A loaf in the oven  '])->assertOk()->assertJsonPath('data.alt', 'A loaf in the oven')->assertJsonPath('data.id', $oven->uuid);
        $this->assertSame('A loaf in the oven', $oven->refresh()->alt);

        foreach ([['alt' => 7], ['alt' => str_repeat('é', 1001)]] as $body) {
            $send($body)->assertUnprocessable()->assertJsonPath('pointer', '/body/alt');
        }

        // An empty object asks for nothing, which is not the same as removing the text.
        $this->call('PATCH', "/api/v1/files/{$oven->uuid}", server: ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => $key['Authorization']], content: '{}')
            ->assertUnprocessable()->assertJsonPath('pointer', '/body/alt');

        $send(['alt' => 'x', 'name' => 'y.jpg'])->assertStatus(400)->assertJsonPath('pointer', '/body/name');
        $this->assertSame(['oven.jpg', 'A loaf in the oven'], [$oven->refresh()->original_name, $oven->alt]);
        $send(['alt' => str_repeat('é', 1000)])->assertOk();
        $send(['alt' => ''])->assertOk()->assertJsonPath('data.alt', null);
        $send(['alt' => null])->assertOk()->assertJsonPath('data.alt', null);
        $send(['alt' => 'x'], $gone->uuid)->assertNotFound()->assertJsonPath('code', 'file_not_found');

        // Another site's key can't reach the file.
        $this->asSite($this->makeSite('other.test'));
        config(['starsystem.multisite' => true]);
        $other = ['Authorization' => 'Bearer '.$this->token($this->person([Ability::MEDIA_UPDATE]), [Ability::MEDIA_UPDATE], name: 'Other')];
        $this->patchJson("http://other.test/api/v1/files/{$oven->uuid}", ['alt' => 'Theirs'], $other)->assertNotFound();
    }

    public function test_a_file_is_uploaded_once()
    {
        $key = $this->as(Ability::MEDIA_UPLOAD);
        $image = fn () => UploadedFile::fake()->image('oven.jpg', 40, 30);
        $form = ['Content-Type' => 'multipart/form-data; boundary=x'];
        $send = fn (array $sent, array $headers = []) => $this->post('/api/v1/files', $sent, [...$key, ...$form, ...$headers]);

        $this->post('/api/v1/files', ['file' => $image()])->assertUnauthorized();
        $this->post('/api/v1/files', ['file' => $image()], $this->as(Ability::MEDIA_VIEW))->assertForbidden()->assertJsonPath('details', ['permission' => 'upload_files']);

        $sent = $image();
        $first = $send(['file' => $sent, 'folder' => '2026/shop', 'alt' => 'An oven'], ['Idempotency-Key' => 'upload-1'])->assertCreated();
        $first->assertJsonPath('data.name', 'oven.jpg')->assertJsonPath('data.width', 40)->assertJsonPath('data.folder', '2026/shop')->assertJsonPath('data.alt', 'An oven');
        $this->assertStringEndsWith('/api/v1/files/'.$first->json('data.id'), (string) $first->headers->get('Location'));
        $this->assertNotNull(File::query()->sole()->uploaded_by);

        $send(['file' => $sent, 'folder' => '2026/shop', 'alt' => 'An oven'], ['Idempotency-Key' => 'upload-1'])->assertCreated()->assertHeader('Idempotent-Replayed', 'true')->assertJsonPath('data.id', $first->json('data.id'));
        $send(['file' => $sent, 'alt' => 'Another'], ['Idempotency-Key' => 'upload-1'])->assertConflict();
        $this->assertSame(1, File::query()->count());

        $this->postJson('/api/v1/files', [], $key)->assertStatus(415)->assertJsonPath('details', ['expected' => 'multipart/form-data']);
        $send(['folder' => 'x', 'file' => 'text'])->assertUnprocessable()->assertJsonPath('pointer', '/body/file');
        $send(['file' => $image(), 'folder' => '../x'])->assertUnprocessable()->assertJsonPath('pointer', '/body/folder');
        $send(['file' => $image(), 'name' => 'x'])->assertStatus(400)->assertJsonPath('pointer', '/body/name');
        $send(['file' => UploadedFile::fake()->createWithContent('page.php', '<?php echo 1;')])->assertUnprocessable()->assertJsonPath('code', 'file_refused');

        config(['files.max_size' => 100]);
        $send(['file' => $image()])->assertStatus(413)->assertJsonPath('code', 'request_too_large')->assertJsonPath('details.max_bytes', 100);
        $this->assertSame(1, File::query()->count());
    }
}
