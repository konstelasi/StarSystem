<?php

namespace Tests\Feature\Api;

use App\Access\Ability;
use App\Access\KeyAbility;
use App\Entries\EntryManager;
use App\Models\SchemaModel;
use App\PublicAccess\PublicAccess;
use App\PublicAccess\PublicModel;
use App\Schema\FieldSpec;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use stdClass;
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
        $this->assertSame('Title in block 1 (Hero) is required.', $wrong([['type' => 'hero', 'data' => new stdClass]], '/body/fields/body/0/data/title'));
        $this->assertSame('"Hero" has no value "subtitle".', $wrong([['type' => 'hero', 'data' => ['title' => 'A', 'subtitle' => 'B']]], '/body/fields/body/0/data/subtitle'));
        $this->assertSame('Title must be text.', $wrong([['type' => 'hero', 'data' => ['title' => 5]]], '/body/fields/body/0/data/title'));
        $this->assertSame('The selected file does not exist.', $wrong([['type' => 'gallery', 'data' => ['pictures' => [(string) Str::uuid()]]]], '/body/fields/body/0/data/pictures'));
        $this->assertSame("Block 1 (Picture) can't be used on this page.", $wrong([['type' => 'picture', 'data' => ['picture' => $photo->uuid]]], '/body/fields/body/0'));
        $this->assertSame('Body must be a list.', $wrong(['type' => 'hero'], '/body/fields/body'));

        $this->keepsAnUnknownBlock($pages, $id, $key);
        $this->keepsWhatAnAppCannotSee($pages, $id, $key);
        $this->keepsHiddenBlocksFromThoseWhoOnlyReadWhatIsPublished($pages);
    }

    /**
     * A key that sees what is published only, and a caller without a key, get
     * no hidden block, and a change by such a key leaves each where it was.
     */
    private function keepsHiddenBlocksFromThoseWhoOnlyReadWhatIsPublished(SchemaModel $pages): void
    {
        app(PublicAccess::class)->put(new PublicModel($pages->id, null));
        $drafts = $this->keyFor([$pages->id => [Ability::ENTRIES_VIEW, Ability::ENTRIES_CREATE, Ability::ENTRIES_UPDATE, Ability::ENTRIES_PUBLISH]]);
        $reader = $this->keyFor([$pages->id => [KeyAbility::ENTRIES_VIEW_PUBLISHED, Ability::ENTRIES_UPDATE, Ability::ENTRIES_PUBLISH]]);
        $photo = $this->photo();
        $text = fn (string $id, string $words) => ['id' => $id, 'type' => 'text', 'data' => ['body' => "<p>{$words}</p>"]];
        $away = ['id' => 'away0001', 'type' => 'hero', 'data' => ['title' => 'Marzipan week', 'picture' => $photo->uuid], 'hidden' => true];
        $last = [...$text('last0001', 'Marzipan again.'), 'hidden' => true];
        $id = $this->api('POST', 'entries/pages', ['fields' => ['title' => 'Holidays', 'body' => [$text('open0001', 'Open.'), $away, $text('rest0001', 'Rest.'), $last]]], $drafts)
            ->assertCreated()->assertJsonPath('data.fields.body.1.hidden', true)->assertJsonMissingPath('data.fields.body.0.hidden')->json('data.id');
        $stored = fn () => array_map(
            fn (array $block) => $block['id'].(isset($block['hidden']) ? ' hidden' : ''),
            app(EntryManager::class)->get($pages, $id)->fields['body'],
        );

        foreach ([null, $reader] as $caller) {
            foreach (["entries/pages/{$id}", 'entries/pages'] as $address) {
                $answer = $this->api('GET', $address, key: $caller)->assertOk()->getContent();
                $this->assertStringContainsString('Rest.', $answer);
                $this->assertStringNotContainsString('Marzipan', $answer);
                $this->assertStringNotContainsString('away0001', $answer);
                $this->assertStringNotContainsString($photo->uuid, $answer);
            }
        }

        // What it was given goes back with a change, which keeps the rest.
        $body = $this->api('GET', "entries/pages/{$id}", key: $reader)->json('data.fields.body');
        $body[1]['data']['body'] = '<p>Rest well.</p>';
        $this->api('PATCH', "entries/pages/{$id}", ['fields' => ['body' => $body]], $reader)->assertOk();
        $this->assertSame(['open0001', 'away0001 hidden', 'rest0001', 'last0001 hidden'], $stored());
        // The block it followed is gone, so it comes first.
        $this->api('PATCH', "entries/pages/{$id}", ['fields' => ['body' => [$body[1]]]], $reader)->assertOk();
        $this->assertSame(['away0001 hidden', 'rest0001', 'last0001 hidden'], $stored());
        $this->api('PATCH', "entries/pages/{$id}", ['fields' => ['body' => null]], $reader)->assertOk();
        $this->assertSame(['away0001 hidden', 'last0001 hidden'], $stored());
        // Ten are the most here, and the two nobody sent count too.
        $full = array_map(fn (int $n) => $text(sprintf('full%04d', $n), 'More.'), range(1, 10));
        $this->api('PATCH', "entries/pages/{$id}", ['fields' => ['body' => $full]], $reader)
            ->assertStatus(422)->assertJsonPath('message', 'This page can hold at most 10 blocks, hidden ones included.');

        // Sent back without the key a block stays hidden, and false shows it.
        $bare = ['id' => 'last0001', 'type' => 'text', 'data' => ['body' => '<p>Marzipan later.</p>']];
        $this->api('PATCH', "entries/pages/{$id}", ['fields' => ['body' => [$bare]]], $drafts)->assertOk();
        $this->assertSame(['last0001 hidden'], $stored());
        $this->api('PATCH', "entries/pages/{$id}", ['fields' => ['body' => [[...$bare, 'hidden' => false]]]], $drafts)
            ->assertOk()->assertJsonMissingPath('data.fields.body.0.hidden');
        $this->assertSame(['last0001'], $stored());
        $this->api('PATCH', "entries/pages/{$id}", ['fields' => ['body' => [[...$bare, 'hidden' => 'yes']]]], $drafts)
            ->assertStatus(422)->assertJsonPath('pointer', '/body/fields/body/0')
            ->assertJsonPath('message', 'Block 1 says neither yes nor no to being hidden. Send true or false.');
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
