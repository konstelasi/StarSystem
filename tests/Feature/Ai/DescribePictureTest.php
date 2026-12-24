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
