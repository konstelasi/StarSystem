<?php

namespace Tests\Feature\Entries;

use App\Api\ApiKeys;
use App\Blocks\BlockField;
use App\Blocks\BlockType;
use App\Blocks\BlockTypeRegistry;
use App\Blocks\BlockTypes;
use App\Entries\EntryManager;
use App\Entries\EntryProposals;
use App\Files\File;
use App\Files\FileStore;
use App\Hooks\HookRegistry;
use App\Hooks\Owner;
use App\Models\ApiKey;
use App\Models\EntryVersion;
use App\Models\SchemaModel;
use App\Models\Site;
use App\Models\User;
use App\Schema\FieldSpec;
use App\Schema\ModelSchema;
use App\Schema\SaveResult;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CrossSite;
use Tests\Concerns\FakeUploads;
use Tests\Concerns\ManagesTestModels;
use Tests\Concerns\UsesStarDust;
use Tests\TestCase;

/**
 * One long scenario, because a StarDust test costs a set-up and a drain
 * however small. It saves through the admin, sending back what the edit page
 * was given, as the form does.
 */
class BlocksFieldTest extends TestCase
{
    use CrossSite, FakeUploads, ManagesTestModels, RefreshDatabase, UsesStarDust;

    private User $editor;

    private SchemaModel $pages;

    private int $entry;

    private string $titleId;

    private string $bodyId;

    protected function setUp(): void
    {
        parent::setUp();

        config(['starsystem.multisite' => true]);
        Storage::fake('files');
    }

    protected function tearDown(): void
    {
        $this->drain();

        parent::tearDown();
    }

    public function test_a_page_of_blocks_from_a_rich_text_field_to_a_restore()
    {
        $this->editor = User::factory()->create();
        $this->titleId = (string) Str::uuid();
        $this->bodyId = (string) Str::uuid();
        $made = $this->manager()->createModel($this->shape('rich_text'));
        $this->assertSame(SaveResult::DONE, $made->status, (string) $made->error());
        $this->pages = $made->model;

        $this->actingAs($this->editor)
            ->post($this->url('admin.models.entries.store', ['model' => $this->pages->id]), ['fields' => ['title' => 'Home', 'body' => '<p>We open at seven.</p>']])
            ->assertSessionHasNoErrors();
        $this->entry = app(EntryManager::class)->page($this->pages)->rows[0]->id;

        // The text the field held is one text block, and saving it changes
        // nothing that a person wrote.
        $this->reshape('blocks');
        $text = ['id' => 'imported', 'type' => 'text', 'data' => ['body' => '<p>We open at seven.</p>']];
        $this->assertSame('<p>We open at seven.</p>', $this->body());
        $this->save([$text])->assertSessionHasNoErrors();
        $this->assertVersion(1);

        $hero = ['id' => 'hero0001', 'type' => 'hero', 'data' => ['title' => 'Fresh bread', 'button_text' => 'Visit us', 'button_link' => '/contact']];
        $this->save([$text, $hero])->assertSessionHasNoErrors();
        $this->assertVersion(2);

        // Back as the database gives it, with its keys in its own order.
        $this->save($this->body())->assertSessionHasNoErrors();
        $this->assertVersion(2);

        $this->save(array_reverse($this->body()))->assertSessionHasNoErrors();
        $this->assertVersion(3);
        $this->assertSame(['hero0001', 'imported'], array_column($this->body(), 'id'));

        $this->refusesWhatIsWrong();
        $this->keepsWhatItHolds();
        $this->asksAboutFiles();
        $this->keepsWhatItsTypeStoppedListing();
        $this->restoresOneBlock();
        $this->restoresWhatIsNowRefused();
        $this->hidesABlock();
        $this->editsAPageOverTheLimit();
    }

    private function refusesWhatIsWrong(): void
    {
        [$hero, $text] = $this->body();
        $many = array_map(fn (int $n) => ['id' => sprintf('%08d', $n), 'type' => 'text', 'data' => ['body' => '<p>More.</p>']], range(1, 51));

        $this->save($many)->assertSessionHasErrors(['fields.body' => 'This page can hold at most 50 blocks.']);
        $this->save([$text, [...$hero, 'data' => [...$hero['data'], 'title' => '']]])
            ->assertSessionHasErrors(['fields.body.1.data.title' => 'The Title in block 2 (Hero) field is required.']);
        $this->save([[...$hero, 'data' => [...$hero['data'], 'button_link' => 'javascript:alert(1)']]])->assertSessionHasErrors('fields.body.0.data.button_link');
        $this->save([['id' => 'abcd1234', 'type' => 'shop.product', 'data' => ['sku' => '1']]])
            ->assertSessionHasErrors(['fields.body.0' => "Block 1 is of a kind this site doesn't have, so it can't be added or changed."]);
        $this->save(['not a block'])->assertSessionHasErrors(['fields.body.0' => "Block 1 isn't a block."]);
        $this->save([['type' => 'text', 'data' => ['body' => str_repeat('a', 500_001)]]])
            ->assertSessionHasErrors(['fields.body' => 'This page holds more than 500 KB of text. Move a part of it to another page.']);
        $this->assertVersion(3);
    }

    private function keepsWhatItHolds(): void
    {
        // Lowered below what the page has, and offering text only.
        $this->reshape('blocks', ['max' => 1, 'allowed' => ['text']]);
        [$hero, $text] = $this->body();

        $this->save([[...$hero, 'data' => [...$hero['data'], 'title' => 'Still fresh']], $text])->assertSessionHasNoErrors();
        $this->assertVersion(4);
        $this->save([$hero, $text, [...$text, 'id' => 'third001']])->assertSessionHasErrors(['fields.body' => 'This page can hold at most 1 block.']);
        // The same number of blocks, but a second hero is a new one.
        $this->save([$hero, [...$hero, 'id' => 'hero0002']])->assertSessionHasErrors(['fields.body.1' => "Block 2 (Hero) can't be used on this page."]);

        // A block of a kind that is gone, with the space the form cuts off.
        $gone = ['id' => 'gone0001', 'type' => 'shop.product', 'data' => ['sku' => 'A1', 'note' => 'Sold out ']];
        app(EntryManager::class)->update($this->pages, $this->entry, ['title' => 'Home', 'body' => [$text, $gone]]);
        $version = $this->version();
        $this->save($this->body())->assertSessionHasNoErrors();
        // The space is still there, so no version was made that nobody asked for.
        $this->assertVersion($version);
        $this->assertSame('Sold out ', $this->body()[1]['data']['note']);
        $this->assertSame('shop.product', $this->body()[1]['type']);
        $this->save([$text, [...$gone, 'data' => ['sku' => 'B2']]])->assertSessionHasErrors('fields.body.1');

        $this->reshape('blocks');
    }

    private function asksAboutFiles(): void
    {
        $picture = app(FileStore::class)->store($this->png());
        $theirs = $this->theirFile();
        $text = $this->body()[0];
        $block = fn (File $file) => ['id' => 'pict0001', 'type' => 'picture', 'data' => ['picture' => $file->uuid, 'caption' => 'The oven']];

        $this->save([$text, $block($theirs)])->assertSessionHasErrors(['fields.body.1.data.picture' => 'The selected file does not exist.']);
        $this->save([$text, $block($picture)])->assertSessionHasNoErrors();

        // The edit page names the files in blocks and describes the types.
        $this->actingAs($this->editor)->get($this->url('admin.models.entries.edit', ['model' => $this->pages->id, 'entry' => $this->entry]))
            ->assertInertia(fn (Assert $page) => $page
                ->where("files.{$picture->uuid}", 'photo.png')
                ->where('blockTypes.0.key', 'hero'));

        $this->namesTheFilesASuggestionAdds($text, $block);

        app(FileStore::class)->delete($picture);
        $this->save([$this->body()[1], $text])->assertSessionHasNoErrors();
        $this->assertSame(['pict0001', 'imported'], array_column($this->body(), 'id'));
    }

    /**
     * The page compares a suggestion block by block, so it needs the name of a
     * file that only the suggested blocks hold.
     *
     * @param  array<string, mixed>  $text
     * @param  Closure(File): array<string, mixed>  $block
     */
    private function namesTheFilesASuggestionAdds(array $text, Closure $block): void
    {
        $suggested = app(FileStore::class)->store($this->png());
        app(ApiKeys::class)->create($this->editor, 'Booking form', [], []);
        $proposal = app(EntryProposals::class)->keep($this->pages, app(EntryManager::class)->get($this->pages, $this->entry), (int) ApiKey::query()->value('id'), ['body' => [$text, $block($suggested)]], null);

        $this->actingAs($this->editor)->get($this->url('admin.models.entries.edit', ['model' => $this->pages->id, 'entry' => $this->entry]))
            ->assertInertia(fn (Assert $page) => $page
                ->has('proposals', 1)
                ->where("files.{$suggested->uuid}", 'photo.png'));

        app(EntryProposals::class)->dismiss($proposal, $this->editor);
    }

    private function keepsWhatItsTypeStoppedListing(): void
    {
        $text = $this->body()[0];
        // As an update that dropped a value would leave it.
        $hero = ['id' => 'hero0003', 'type' => 'hero', 'data' => ['title' => 'Old', 'old_note' => 'From before']];
        app(EntryManager::class)->update($this->pages, $this->entry, ['title' => 'Home', 'body' => [$text, $hero]]);

        $this->save([$text, [...$hero, 'data' => ['title' => 'New']]])->assertSessionHasNoErrors();

        $this->assertSame('From before', $this->body()[1]['data']['old_note']);
        $kept = EntryVersion::query()->where('entry_id', $this->entry)->orderByDesc('version')->firstOrFail();
        $this->assertSame('From before', $kept->held($this->pages->fields->firstWhere('key', 'body'))['value'][1]['data']['old_note']);
    }

    private function restoresOneBlock(): void
    {
        $alone = [['id' => 'alone001', 'type' => 'text', 'data' => ['body' => '<p>Alone.</p>']]];
        $this->save($alone)->assertSessionHasNoErrors();
        $then = $this->version();
        $this->save([...$alone, ['id' => 'other001', 'type' => 'text', 'data' => ['body' => '<p>Other.</p>']]])->assertSessionHasNoErrors();

        $this->restore($then);
        $this->assertVersion($then + 2);
        $this->assertEquals($alone, $this->body());
    }

    /** What an old version held was accepted for this entry once, so it can come back. */
    private function restoresWhatIsNowRefused(): void
    {
        $text = ['id' => 'keep0001', 'type' => 'text', 'data' => ['body' => '<p>Kept.</p>']];
        $picture = app(FileStore::class)->store($this->png());
        $photo = ['id' => 'pict0002', 'type' => 'picture', 'data' => ['picture' => $picture->uuid, 'caption' => 'The shop']];
        $this->save([$text, $photo])->assertSessionHasNoErrors();
        $then = $this->version();
        $this->save([$text])->assertSessionHasNoErrors();
        app(FileStore::class)->delete($picture);

        // A picture that was deleted since.
        $this->restore($then);
        $this->assertSame(['keep0001', 'pict0002'], array_column($this->body(), 'id'));
        $this->assertSame($picture->uuid, $this->body()[1]['data']['picture']);
        $this->save($this->body(), 'Home again')->assertSessionHasNoErrors();

        // A block of a module that was turned off since.
        $gone = ['id' => 'gone0002', 'type' => 'shop.product', 'data' => ['sku' => 'C3']];
        app(EntryManager::class)->update($this->pages, $this->entry, ['title' => 'Home', 'body' => [$text, $gone]]);
        $then = $this->version();
        $this->save([$text])->assertSessionHasNoErrors();
        $this->restore($then);
        $this->assertSame(['keep0001', 'gone0002'], array_column($this->body(), 'id'));

        // A block of a type this site isn't offered any more, as after a
        // change of theme. A restore puts it back, and neither a person nor a
        // suggestion may add it.
        $this->addTypeNotOffered();
        $offer = ['id' => 'offr0001', 'type' => 'shop.offer', 'data' => ['name' => 'Rye']];
        app(EntryManager::class)->update($this->pages, $this->entry, ['title' => 'Home', 'body' => [$text, $offer]]);
        $then = $this->version();
        $this->save([$text])->assertSessionHasNoErrors();
        $this->save([$text, $offer])->assertSessionHasErrors(['fields.body.1' => "Block 2 (Offer) can't be used on this site."]);
        $proposals = app(EntryProposals::class);
        $proposal = $proposals->keep($this->pages, app(EntryManager::class)->get($this->pages, $this->entry), (int) ApiKey::query()->value('id'), ['body' => [$text, $offer]], null);
        $this->assertSame("Block 2 (Offer) can't be used on this site.", $proposals->accept($this->pages, $this->entry, $proposal, $this->editor));
        $proposals->dismiss($proposal, $this->editor);
        $this->restore($then);
        $this->assertSame(['keep0001', 'offr0001'], array_column($this->body(), 'id'));
        app(EntryManager::class)->update($this->pages, $this->entry, ['title' => 'Home', 'body' => [$text, $gone]]);

        // A limit that was lowered since.
        $then = $this->version();
        $this->save([$text])->assertSessionHasNoErrors();
        $this->reshape('blocks', ['max' => 1]);
        $this->restore($then);
        $this->assertSame(['keep0001', 'gone0002'], array_column($this->body(), 'id'));
    }

    /** A type a module has, which this site is not offered. */
    private function addTypeNotOffered(): void
    {
        app(HookRegistry::class)->asOwner(new Owner('shop', 'Shop', ['block_type']), fn () => app(BlockTypes::class)->add('shop.offer', new class extends BlockType
        {
            public function key(): string
            {
                return 'shop.offer';
            }

            public function label(): string
            {
                return 'Offer';
            }

            public function description(): string
            {
                return 'One thing that is for sale.';
            }

            public function icon(): string
            {
                return 'blocks';
            }

            public function fields(): array
            {
                return [new BlockField('name', 'Name', 'text')];
            }

            public function offered(Site $site): bool
            {
                return false;
            }
        }));
        $this->app->forgetInstance(BlockTypeRegistry::class);
    }

    /** A rich text field has no limit, so its page can be too long once it is blocks. */
    /** Hiding alone is a save, and an older version brings the block back into view. */
    private function hidesABlock(): void
    {
        $shown = [
            ['id' => 'show0001', 'type' => 'text', 'data' => ['body' => '<p>Open.</p>']],
            ['id' => 'away0001', 'type' => 'text', 'data' => ['body' => '<p>Holiday hours.</p>']],
        ];
        $this->save($shown)->assertSessionHasNoErrors();
        $then = $this->version();

        $this->save([$shown[0], [...$shown[1], 'hidden' => true]])->assertSessionHasNoErrors();
        $this->assertVersion($then + 1);
        $this->assertTrue($this->body()[1]['hidden']);
        $this->assertArrayNotHasKey('hidden', $this->body()[0]);
        $this->save($this->body())->assertSessionHasNoErrors();
        $this->assertVersion($then + 1);

        $this->save([$shown[0], [...$shown[1], 'hidden' => 'perhaps']])
            ->assertSessionHasErrors(['fields.body.1' => 'Block 2 says neither yes nor no to being hidden. Send true or false.']);

        $this->restore($then);
        $this->assertVersion($then + 2);
        $this->assertEquals($shown, $this->body());
    }

    private function editsAPageOverTheLimit(): void
    {
        $long = fn (int $letters) => [['id' => 'long0001', 'type' => 'text', 'data' => ['body' => str_repeat('a', $letters)]]];
        app(EntryManager::class)->update($this->pages, $this->entry, ['title' => 'Home', 'body' => $long(600_000)]);

        $this->save($this->body(), 'Home at last')->assertSessionHasNoErrors();
        $this->save($long(550_000))->assertSessionHasNoErrors();
        $this->save($long(560_000))->assertSessionHasErrors('fields.body');
    }

    private function restore(int $then): void
    {
        $this->app['session']->forget('errors');
        $this->actingAs($this->editor)
            ->post($this->url('admin.models.entries.versions.restore', ['model' => $this->pages->id, 'entry' => $this->entry, 'version' => $then]), ['current' => $this->version()])
            ->assertSessionHasNoErrors();
    }

    /**
     * The model with its two fields, the second of the given type.
     *
     * @param  array<string, mixed>  $settings
     */
    private function shape(string $type, array $settings = []): ModelSchema
    {
        return new ModelSchema('pages', 'Pages', fields: [
            new FieldSpec($this->titleId, 'title', 'Title', 'text'),
            new FieldSpec($this->bodyId, 'body', 'Body', $type, $settings),
        ]);
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function reshape(string $type, array $settings = []): void
    {
        $result = $this->manager()->save($this->pages->refresh(), $this->shape($type, $settings));
        $this->assertSame(SaveResult::DONE, $result->status, (string) $result->error());
        $this->drain();
        $this->pages->refresh()->load('fields');
    }

    /**
     * @param  array<array-key, mixed>|string  $body
     */
    private function save(array|string $body, string $title = 'Home'): TestResponse
    {
        $this->app['session']->forget('errors');

        return $this->actingAs($this->editor)->put(
            $this->url('admin.models.entries.update', ['model' => $this->pages->id, 'entry' => $this->entry]),
            ['fields' => ['title' => $title, 'body' => $body]],
        );
    }

    private function body(): mixed
    {
        return app(EntryManager::class)->get($this->pages, $this->entry)->fields['body'];
    }

    private function version(): int
    {
        return app(EntryManager::class)->version(app(EntryManager::class)->get($this->pages, $this->entry));
    }

    private function assertVersion(int $version): void
    {
        $this->assertSame($version, $this->version());
    }

    private function theirFile(): File
    {
        $ours = $this->site;
        $this->asSite($this->makeSite(Str::lower(Str::random(12)).'.test'));
        $file = app(FileStore::class)->store($this->png('theirs.png'));
        $this->asSite($ours);

        return $file;
    }
}
