<?php

namespace Tests\Unit\AiApps;

use App\AiApps\Tools\BlockTexts;
use App\AiApps\Tools\Texts;
use App\Api\Refusal;
use App\Models\SchemaField;
use App\Models\SchemaModel;
use Tests\TestCase;

class BlockTextsTest extends TestCase
{
    private function model(): SchemaModel
    {
        return (new SchemaModel)->setRelation('fields', collect([
            (new SchemaField)->forceFill(['key' => 'title', 'type' => 'text']),
            (new SchemaField)->forceFill(['key' => 'content', 'type' => 'blocks']),
        ]));
    }

    /**
     * @return array<string, mixed> As the content API writes an entry's fields.
     */
    private function page(string $body = '<p>We bake <strong>sourdough</strong>.</p>'): array
    {
        return ['title' => 'Home', 'content' => [
            ['id' => 'hero0001', 'type' => 'hero', 'data' => ['title' => 'Open again', 'text' => null, 'picture' => ['id' => 'a', 'name' => 'oven.jpg'], 'button_text' => null, 'button_link' => '/contact']],
            ['id' => 'text0001', 'type' => 'text', 'data' => ['body' => $body]],
            ['id' => 'gone0001', 'type' => 'shop.product', 'data' => null],
        ]];
    }

    public function test_the_texts_of_blocks_have_names_of_their_own()
    {
        $texts = app(BlockTexts::class);

        $this->assertSame(
            ['content.hero0001.title' => 'Open again', 'content.text0001.body' => '<p>We bake <strong>sourdough</strong>.</p>'],
            $texts->flatten($this->model(), $this->page()),
        );
        $this->assertSame(['field' => 'content', 'id' => 'hero0001', 'key' => 'title'], BlockTexts::split('content.hero0001.title'));

        foreach (['title', 'content.hero0001', 'content.hero1.title', 'content.hero0001.title.x', 'content.HERO0001.title'] as $name) {
            $this->assertNull(BlockTexts::split($name), $name);
        }

        $page = $this->page();
        $put = $texts->put($page['content'], 'hero0001', 'title', 'Open daily');
        $this->assertSame('Open daily', $put[0]['data']['title']);
        $this->assertSame([$page['content'][1], $page['content'][2]], [$put[1], $put[2]]);
    }

    public function test_a_name_that_points_at_no_text_is_refused()
    {
        $texts = app(BlockTexts::class);
        $find = fn (string $name) => $texts->find($this->model(), $this->page(), $name, '/arguments/field');

        $this->assertSame('Open again', $find('content.hero0001.title'));
        $this->assertNull($find('content.hero0001.text'), 'An empty value is a text all the same.');

        foreach ([
            'title.hero0001.title' => '"title" holds no blocks.',
            'content.zzzzzzzz.title' => 'This entry has no block "zzzzzzzz" in "content".',
            'content.gone0001.title' => 'Block "gone0001" comes from a module or theme that isn\'t there, so its texts can\'t be read or changed.',
            'content.hero0001.picture' => 'This Hero block has no text called "picture".',
            'content.hero0001.subtitle' => 'This Hero block has no text called "subtitle".',
        ] as $name => $message) {
            try {
                $find($name);
                $this->fail("{$name} should be refused.");
            } catch (Refusal $e) {
                $this->assertSame($message, $e->getMessage());
            }
        }
    }

    public function test_each_text_in_a_block_is_cut_by_itself()
    {
        $texts = app(BlockTexts::class);
        $long = str_repeat('é', Texts::PART + 5);

        [$fields, $cut] = $texts->parts($this->model(), $this->page($long));

        $this->assertSame(['content.text0001.body' => ['length' => Texts::PART + 5, 'next_from' => Texts::PART]], $cut);
        $this->assertSame(Texts::PART, mb_strlen($fields['content'][1]['data']['body']));
        $this->assertSame(['title', 'content'], array_keys($fields));
        $this->assertSame('oven.jpg', $fields['content'][0]['data']['picture']['name']);
        $this->assertSame('Open again', $fields['content'][0]['data']['title']);
    }

    public function test_a_long_page_gives_less_of_its_longest_texts()
    {
        $blocks = array_map(fn (int $n) => ['id' => sprintf('text%04d', $n), 'type' => 'text', 'data' => ['body' => str_repeat('a', 3000)]], range(1, 100));

        [$fields, $cut] = app(BlockTexts::class)->parts($this->model(), ['content' => $blocks]);

        $this->assertLessThanOrEqual(Texts::MOST, mb_strlen((string) json_encode($fields)));
        $this->assertCount(100, $fields['content']);
        $this->assertCount(100, $cut);
    }

    public function test_a_list_and_a_search_see_the_words()
    {
        $texts = app(BlockTexts::class);

        $this->assertSame(['title' => 'Home', 'content' => 'Open again We bake sourdough.'], $texts->inWords($this->model(), $this->page()));

        $seen = (string) json_encode($texts->searchable($this->model(), $this->page()));
        $this->assertStringContainsString('oven.jpg', $seen);
        $this->assertStringNotContainsString('strong>', $seen);
        $this->assertStringNotContainsString('hero0001', $seen);

        // A hidden block is left out of the short text, and a search by a key
        // that was given it finds its words.
        $page = $this->page();
        $page['content'][0]['hidden'] = true;

        $this->assertSame('We bake sourdough.', $texts->inWords($this->model(), $page)['content']);
        $this->assertStringContainsString('Open again', (string) json_encode($texts->searchable($this->model(), $page)));
        $this->assertTrue($texts->written($page['content'])[0]['hidden']);
    }
}
