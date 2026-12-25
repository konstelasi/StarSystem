<?php

namespace Tests\Feature\Entries;

use App\Entries\EntryFiles;
use App\Files\File;
use App\Files\FileStore;
use App\Models\SchemaField;
use App\Models\SchemaModel;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use StarDust\Read\Entry;
use Tests\Concerns\CrossSite;
use Tests\Concerns\FakeUploads;
use Tests\TestCase;

class EntryFilesTest extends TestCase
{
    use CrossSite, FakeUploads, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('files');
        $this->asSite($this->defaultSite());
    }

    public function test_a_picked_file_must_be_one_this_site_has()
    {
        $file = $this->stored();

        $this->assertSame([], $this->check($file->uuid));
        $this->assertSame(['fields.cover' => 'The selected file does not exist.'], $this->check((string) Str::uuid()));

        $this->asSite($this->makeSite('other.test'));
        $theirs = $this->stored();
        $this->asSite($this->defaultSite());

        $this->assertArrayHasKey('fields.cover', $this->check($theirs->uuid));
        $this->assertArrayHasKey('fields.cover', $this->check([$file->uuid, $theirs->uuid]));
    }

    public function test_a_deleted_file_stays_but_cannot_be_newly_picked()
    {
        $file = $this->stored();
        app(FileStore::class)->delete($file);

        $this->assertSame([], $this->check($file->uuid, held: $file->uuid));
        $this->assertArrayHasKey('fields.cover', $this->check($file->uuid));
    }

    public function test_the_allowed_file_types_are_enforced()
    {
        $pdf = $this->stored();
        $png = app(FileStore::class)->store($this->png());

        $this->assertSame([], $this->check($pdf->uuid, ['.pdf']));
        $this->assertSame(['fields.cover' => '"photo.png" isn\'t one of the allowed file types (.pdf).'], $this->check($png->uuid, ['.pdf']));
        $this->assertSame([], $this->check($png->uuid, ['image/*']));
        $this->assertSame([], $this->check($pdf->uuid, ['png', 'application/pdf']));
        $this->assertArrayHasKey('fields.cover', $this->check($pdf->uuid, ['image/*']));
        $this->assertSame([], $this->check($pdf->uuid, [' ']));
    }

    /**
     * @param  string|list<string>  $value
     * @param  list<string>  $accept
     * @return array<string, string>
     */
    private function check(string|array $value, array $accept = [], ?string $held = null): array
    {
        $model = new SchemaModel;
        $model->setRelation('fields', new Collection([
            new SchemaField(['key' => 'cover', 'type' => 'file', 'settings' => ['accept' => $accept]]),
        ]));
        $stored = $held === null ? null : new Entry(1, 1, 1, ['cover' => $held], now()->toImmutable(), null);

        return app(EntryFiles::class)->check($model, ['cover' => $value], $stored);
    }

    private function stored(): File
    {
        return app(FileStore::class)->store($this->upload('a.pdf', $this->pdfBytes()));
    }
}
