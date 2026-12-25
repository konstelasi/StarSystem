<?php

namespace Tests\Feature\Api;

use App\Access\Ability;
use App\Entries\EntryManager;
use App\Models\SchemaModel;
use App\Schema\FieldSpec;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\MakesApiContent;
use Tests\Concerns\UsesStarDust;
use Tests\TestCase;

/**
 * A blocks field as an app meets it: described, written, read back and
 * refused.
 */
class BlocksInApiTest extends TestCase
{
    use MakesApiContent, RefreshDatabase, UsesStarDust;

    public function test_blocks_are_described_written_and_read()
    {
        config(['starsystem.multisite' => true]);
        $pages = $this->contentModel('pages', [
            new FieldSpec((string) Str::uuid(), 'title', 'Title', 'text', required: true),
            new FieldSpec((string) Str::uuid(), 'body', 'Body', 'blocks', ['allowed' => ['hero', 'text', 'gallery'], 'max' => 10]),
        ]);
        $this->drain();
        $key = $this->keyFor([$pages->id => [Ability::ENTRIES_VIEW, Ability::ENTRIES_CREATE, Ability::ENTRIES_UPDATE]]);
        $photo = $this->photo();

        $field = $this->api('GET', 'models/pages', key: $key)->assertOk()->json('data.fields.1');
        $this->assertSame('blocks', $field['type']);
        $this->assertSame(10, $field['settings']['max']);
        $this->assertSame(['hero', 'text', 'gallery'], array_column($field['settings']['types'], 'type'));
        $pictures = $field['settings']['types'][2]['fields'][0];
        $this->assertSame(['pictures', 'file', true, true], [$pictures['name'], $pictures['type'], $pictures['multiple'], $pictures['required']]);

        $created = $this->api('POST', 'entries/pages', ['fields' => ['title' => 'Home', 'body' => [
            ['type' => 'hero', 'data' => ['title' => 'Fresh bread', 'button_link' => '/contact']],
            ['type' => 'text', 'data' => ['body' => '<p onclick="x()">Hello</p><script>alert(1)</script>']],
            ['type' => 'gallery', 'data' => ['pictures' => [$photo->uuid]]],
        ]]], $key)->assertCreated();
        $id = $created->json('data.id');
        $body = $created->json('data.fields.body');

        $this->assertSame(['hero', 'text', 'gallery'], array_column($body, 'type'));
        $this->assertMatchesRegularExpression('/\A[a-z0-9]{8}\z/', $body[0]['id']);
        $this->assertSame('<p>Hello</p>', $body[1]['data']['body']);
        $this->assertSame($photo->uuid, $body[2]['data']['pictures'][0]['id']);
        $this->assertNull($body[0]['data']['text']);

        // What came out can be sent back. Only the cleaned text is new.
        $this->api('PATCH', "entries/pages/{$id}", ['fields' => ['body' => $body]], $key)->assertOk()->assertJsonPath('data.version', 2);
        $this->api('PATCH', "entries/pages/{$id}", ['fields' => ['body' => $body]], $key)->assertOk()->assertJsonPath('data.version', 2);

        $wrong = fn (array $blocks, string $pointer) => $this->api('PATCH', "entries/pages/{$id}", ['fields' => ['body' => $blocks]], $key)
            ->assertStatus(422)->assertJsonPath('pointer', $pointer)->json('message');

        $this->assertSame('Title in block 1 (Hero) is required.', $wrong([['type' => 'hero', 'data' => []]], '/body/fields/body/0/data/title'));
        $this->assertSame('"Hero" has no value "subtitle".', $wrong([['type' => 'hero', 'data' => ['title' => 'A', 'subtitle' => 'B']]], '/body/fields/body/0/data/subtitle'));
        $this->assertSame('Title must be text.', $wrong([['type' => 'hero', 'data' => ['title' => 5]]], '/body/fields/body/0/data/title'));
        $this->assertSame('The selected file does not exist.', $wrong([['type' => 'gallery', 'data' => ['pictures' => [(string) Str::uuid()]]]], '/body/fields/body/0/data/pictures'));
        $this->assertSame("Block 1 (Picture) can't be used on this page.", $wrong([['type' => 'picture', 'data' => ['picture' => $photo->uuid]]], '/body/fields/body/0'));
        $this->assertSame('Body must be a list.', $wrong(['type' => 'hero'], '/body/fields/body'));

        $this->keepsAnUnknownBlock($pages, $id, $key);
        $this->keepsWhatAnAppCannotSee($pages, $id, $key);
    }

    private function keepsAnUnknownBlock(SchemaModel $pages, int $id, string $key): void
    {
        $gone = ['id' => 'gone0001', 'type' => 'shop.product', 'data' => ['sku' => 'A1', 'tags' => ['new']]];
        app(EntryManager::class)->update($pages, $id, ['title' => 'Home', 'body' => [$gone]]);

        $body = $this->api('GET', "entries/pages/{$id}", key: $key)->assertOk()->json('data.fields.body');
        $this->assertEquals([[...$gone, 'data' => null]], $body);

        $version = $this->api('PATCH', "entries/pages/{$id}", ['fields' => ['body' => $body]], $key)->assertOk()->json('data.version');
        $this->assertSame($version, $this->api('PATCH', "entries/pages/{$id}", ['fields' => ['title' => 'Home']], $key)->json('data.version'));
        $this->assertEquals([$gone], app(EntryManager::class)->get($pages, $id)->fields['body']);

        $this->api('PATCH', "entries/pages/{$id}", ['fields' => ['body' => [[...$body[0], 'id' => 'gone0002']]]], $key)
            ->assertStatus(422)->assertJsonPath('pointer', '/body/fields/body/0');
    }

    /** A deleted picture is read as null, and sending a block back leaves it in place. */
    private function keepsWhatAnAppCannotSee(SchemaModel $pages, int $id, string $key): void
    {
        [$oven, $shop, $bread, $new] = [$this->photo(), $this->photo(), $this->photo(), $this->photo()];
        app(EntryManager::class)->update($pages, $id, ['title' => 'Home', 'body' => [
            ['id' => 'pict0001', 'type' => 'picture', 'data' => ['picture' => $oven->uuid]],
            ['id' => 'hero0001', 'type' => 'hero', 'data' => ['title' => 'Bread', 'picture' => $shop->uuid]],
            ['id' => 'gall0001', 'type' => 'gallery', 'data' => ['pictures' => [$oven->uuid, $bread->uuid]]],
        ]]);
        $oven->delete();
        $shop->delete();

        $body = $this->api('GET', "entries/pages/{$id}", key: $key)->assertOk()->json('data.fields.body');
        $this->assertNull($body[0]['data']['picture']);
        $body[1]['data']['title'] = 'Fresh bread';
        $this->api('PATCH', "entries/pages/{$id}", ['fields' => ['body' => $body]], $key)->assertOk();

        $stored = fn () => array_column(app(EntryManager::class)->get($pages, $id)->fields['body'], 'data', 'id');
        $this->assertSame($oven->uuid, $stored()['pict0001']['picture']);
        $this->assertSame($shop->uuid, $stored()['hero0001']['picture']);
        $this->assertEqualsCanonicalizing([$oven->uuid, $bread->uuid], $stored()['gall0001']['pictures']);

        // A picture the app chooses takes the place of the one it couldn't see.
        $body[0]['data']['picture'] = $new->uuid;
        $this->api('PATCH', "entries/pages/{$id}", ['fields' => ['body' => $body]], $key)->assertOk();
        $this->assertSame($new->uuid, $stored()['pict0001']['picture']);
    }
}
