<?php

namespace Tests\Unit\Blocks;

use App\Blocks\BlockField;
use App\Blocks\BlockList;
use App\Blocks\BlockTypeRegistry;
use InvalidArgumentException;
use Tests\TestCase;

class BlockListTest extends TestCase
{
    public function test_the_core_brings_seven_types()
    {
        $this->assertSame(['hero', 'text', 'picture', 'picture_text', 'gallery', 'quote', 'question'], array_keys(app(BlockTypeRegistry::class)->all()));
        $this->assertSame('button_text', app(BlockTypeRegistry::class)->find('hero')?->value('button_link')?->linkText);
    }

    public function test_a_value_of_a_block_is_a_field_type_of_the_core()
    {
        foreach ([
            ['key', 'relation', []],
            ['Key', 'text', []],
            ['key', 'select', ['multiple' => true]],
        ] as [$key, $type, $settings]) {
            try {
                new BlockField($key, 'Label', $type, settings: $settings);
                $this->fail("{$key} of {$type} should be refused.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_normalizing_orders_the_values_and_is_the_same_twice()
    {
        $once = $this->blocks()->normalize([
            ['type' => 'hero', 'data' => ['extra' => 'x', 'button_link' => '', 'title' => 'Open again']],
            ['id' => 'b81mz5qa', 'type' => 'gallery', 'data' => ['pictures' => 'abc', 'caption' => '']],
        ]);

        // What the type doesn't list comes after what it does.
        $this->assertSame(['title' => 'Open again', 'text' => null, 'picture' => null, 'button_text' => null, 'button_link' => null, 'extra' => 'x'], $once[0]['data']);
        $this->assertSame(['pictures' => ['abc'], 'caption' => null], $once[1]['data']);
        $this->assertSame('b81mz5qa', $once[1]['id']);
        $this->assertMatchesRegularExpression('/\A[a-z0-9]{8}\z/', $once[0]['id']);
        $this->assertSame($once, $this->blocks()->normalize($once));
        $plain = [['type' => 'hero', 'data' => ['title' => 'Open again']]];
        $this->assertSame($this->blocks()->normalize($plain)[0]['id'], $this->blocks()->normalize($plain)[0]['id']);
    }

    public function test_values_a_type_stopped_listing_are_carried_and_new_ones_are_not_taken()
    {
        $stored = [['id' => 'k3f9a2c1', 'type' => 'text', 'data' => ['body' => 'Hi', 'old_note' => 'Kept']]];
        $sent = $this->blocks()->normalize([
            ['id' => 'k3f9a2c1', 'type' => 'text', 'data' => ['body' => 'Hello', 'old_note' => 'Changed', 'invented' => 'x']],
            // A copy is a new block, so it has none of the old values.
            ['id' => 'copy0001', 'type' => 'text', 'data' => ['body' => 'Hi', 'old_note' => 'Kept']],
        ]);

        $carried = $this->blocks()->carry($sent, $stored);

        $this->assertSame(['body' => 'Hello', 'old_note' => 'Kept'], $carried[0]['data']);
        $this->assertSame(['body' => 'Hi'], $carried[1]['data']);
        // Also when the sender left them out.
        $this->assertSame(['body' => 'Hi', 'old_note' => 'Kept'], $this->blocks()->carry($this->blocks()->normalize([['id' => 'k3f9a2c1', 'type' => 'text', 'data' => ['body' => 'Hi']]]), $stored)[0]['data']);
        $this->assertNull($this->blocks()->carry(null, $stored));

        // A form cuts the spaces off what it sends, so a type that is gone keeps the stored copy.
        $gone = [['id' => 'gone0001', 'type' => 'shop.product', 'data' => ['note' => 'Sold out ']]];
        $trimmed = [['id' => 'gone0001', 'type' => 'shop.product', 'data' => ['note' => 'Sold out']]];
        $this->assertSame($gone, $this->blocks()->carry($trimmed, $gone));
        $this->assertSame($trimmed, $this->blocks()->carry($trimmed, []));
    }

    public function test_an_id_that_is_taken_or_wrong_is_replaced()
    {
        $blocks = $this->blocks()->normalize(array_fill(0, 3, ['id' => 'k3f9a2c1', 'type' => 'text', 'data' => ['body' => 'Same']]));

        $this->assertSame('k3f9a2c1', $blocks[0]['id']);
        $this->assertCount(3, array_unique(array_column($blocks, 'id')));
        $this->assertNotSame('AB', $this->blocks()->normalize([['id' => 'AB', 'type' => 'text', 'data' => []]])[0]['id']);
    }

    public function test_a_block_without_an_id_takes_none_that_another_block_came_with()
    {
        $plain = ['type' => 'text', 'data' => ['body' => 'Open at seven']];
        $first = $this->blocks()->normalize([$plain])[0];
        $changed = [...$first, 'data' => ['body' => 'Open at eight']];

        // The first version is sent again, on top and without an id.
        $blocks = $this->blocks()->normalize([$plain, $changed]);

        $this->assertSame($first['id'], $blocks[1]['id']);
        $this->assertNotSame($first['id'], $blocks[0]['id']);
    }

    public function test_old_text_reads_as_one_text_block()
    {
        $this->assertSame([['id' => 'imported', 'type' => 'text', 'data' => ['body' => '<p>Hi</p>']]], BlockList::read('<p>Hi</p>'));
        $this->assertSame('imported', $this->blocks()->normalize('<p>Hi</p>')[0]['id']);
        $this->assertSame([], BlockList::read(''));
        $this->assertSame([], BlockList::read(7));
        $this->assertSame([], BlockList::read(['no block', ['type' => 3], ['data' => []]]));
        $this->assertNull($this->blocks()->normalize([]));
    }

    public function test_an_unknown_type_is_kept_as_it_is()
    {
        $block = ['id' => 'p07xw4de', 'type' => 'shop.product', 'data' => ['z' => 1, 'a' => ['d' => '', 'b' => [2, 1]]]];
        $stored = $this->blocks()->normalize([$block]);

        $this->assertSame(['a' => ['b' => [2, 1], 'd' => ''], 'z' => 1], $stored[0]['data']);

        $sent = [['id' => 'p07xw4de', 'type' => 'shop.product', 'data' => null]];

        $this->assertSame($stored, $this->blocks()->keep($sent, $stored));
        // Only the block the entry holds under that id and type comes back.
        $other = [['id' => 'p07xw4de', 'type' => 'shop.other', 'data' => null], ['id' => 'aaaaaaaa', 'type' => 'shop.product', 'data' => null]];
        $this->assertSame($other, $this->blocks()->keep($other, $stored));
    }

    public function test_a_value_nobody_filled_in_is_no_change()
    {
        $held = fn (array $data) => BlockList::comparable([['data' => $data]]);

        $this->assertSame($held(['a' => 'x']), $held(['a' => 'x', 'b' => null]));
        $this->assertNotSame($held(['a' => 'x']), $held(['a' => 'x', 'b' => 'y']));
        // In a list the place counts.
        $this->assertNotSame($held(['a' => ['x']]), $held(['a' => [null, 'x']]));
    }

    public function test_the_words_and_files_of_the_blocks()
    {
        $stored = [
            ['id' => 'aaaaaaaa', 'type' => 'hero', 'data' => ['title' => '<b>Open</b>', 'picture' => 'ABC', 'button_link' => '/contact']],
            ['id' => 'bbbbbbbb', 'type' => 'text', 'data' => ['body' => '<p>From <strong>Mon</strong>day</p><p>we bake &amp; sell.</p>']],
            ['id' => 'cccccccc', 'type' => 'gallery', 'data' => ['pictures' => ['def', 'abc'], 'caption' => ' ']],
            ['id' => 'dddddddd', 'type' => 'shop.product', 'data' => ['picture' => 'zzz', 'title' => 'Unknown']],
        ];

        $this->assertSame(['abc', 'def'], $this->blocks()->fileIds($stored));
        $this->assertSame([['aaaaaaaa', 'title'], ['bbbbbbbb', 'body']], array_map(fn (array $text) => [$text['id'], $text['key']], $this->blocks()->texts($stored)));
        $this->assertSame('<b>Open</b> From Monday we bake & sell.', $this->blocks()->words($stored));
    }

    public function test_a_block_is_hidden_by_anything_that_means_yes_and_the_key_is_there_only_then()
    {
        $block = fn (string $id, array $more = []) => ['id' => $id, 'type' => 'text', 'data' => ['body' => $id], ...$more];
        $stored = [
            $block('aaaaaaaa'),
            $block('bbbbbbbb', ['hidden' => true]),
            $block('cccccccc', ['hidden' => 1]),
            $block('dddddddd', ['hidden' => 'yes']),
            $block('eeeeeeee', ['hidden' => 'false']),
            $block('ffffffff', ['hidden' => 0]),
        ];
        $hidden = [false, true, true, true, false, false];

        foreach ([BlockList::read($stored), $this->blocks()->normalize($stored)] as $blocks) {
            $this->assertSame($hidden, array_map(fn (array $block) => ($block['hidden'] ?? false) === true, $blocks));
            $this->assertSame($hidden, array_map(fn (array $block) => array_key_exists('hidden', $block), $blocks));
        }

        $this->assertSame(['aaaaaaaa', 'eeeeeeee', 'ffffffff'], array_column(BlockList::visible($stored), 'id'));
        $this->assertSame([0, 1, 2], array_keys(BlockList::visible($stored)));
        $this->assertSame('<p>Old</p>', BlockList::visible('<p>Old</p>'));
        $this->assertNull(BlockList::visible(null));
        $this->assertSame('aaaaaaaa eeeeeeee ffffffff', $this->blocks()->words($stored));
        // A list of entries still counts them.
        $this->assertSame('1 block', $this->blocks()->summary([$block('aaaaaaaa', ['hidden' => true])]));
    }

    public function test_hiding_a_block_is_a_change_and_keeps_its_id_and_values()
    {
        $shown = [['type' => 'text', 'data' => ['body' => 'Hi', 'old_note' => 'Kept']]];
        $hidden = [[...$shown[0], 'hidden' => true]];
        $stored = $this->blocks()->normalize($shown);

        $this->assertSame($stored[0]['id'], $this->blocks()->normalize($hidden)[0]['id']);
        $this->assertNotSame(BlockList::comparable($stored), BlockList::comparable($this->blocks()->normalize($hidden)));
        $this->assertTrue($this->blocks()->carry($this->blocks()->normalize($hidden), $stored)[0]['hidden']);

        $gone = [['id' => 'gone0001', 'type' => 'shop.product', 'data' => ['note' => 'Sold out'], 'hidden' => true]];
        $this->assertSame($gone, $this->blocks()->carry($gone, $gone));
        $this->assertSame($gone, $this->blocks()->keep([[...$gone[0], 'data' => null]], $gone));
    }

    private function blocks(): BlockList
    {
        return app(BlockList::class);
    }
}
