<?php

namespace Tests\Unit\AiApps;

use App\AiApps\Tools\Texts;
use PHPUnit\Framework\TestCase;

class TextsTest extends TestCase
{
    private function letters(mixed $value): int
    {
        return mb_strlen((string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    public function test_a_list_that_is_too_long_gives_less_of_each_text()
    {
        $entry = ['id' => 1, 'fields' => (object) array_fill_keys(array_map(fn ($n) => "text_{$n}", range(1, 20)), str_repeat('a', 300))];

        [$few, $cut] = Texts::list([$entry], []);
        $this->assertSame(200, strlen($few[0]['fields']->text_1));
        $this->assertCount(20, $cut);

        [$many] = Texts::list(array_fill(0, 25, $entry), []);
        $this->assertLessThanOrEqual(Texts::MOST, $this->letters($many));
        $this->assertSame(40, strlen($many[24]['fields']->text_1));
    }

    public function test_a_list_that_is_long_without_its_texts_keeps_what_every_entry_has()
    {
        $entry = ['id' => 1, 'fields' => (object) ['links' => range(100000, 101000)]];

        [$entries, $cut] = Texts::list(array_fill(0, 25, $entry), []);

        $this->assertSame([1, []], [$entries[0]['id'], (array) $entries[0]['fields']]);
        $this->assertSame(['links'], $cut);
    }

    public function test_the_longest_texts_of_an_entry_give_way_first()
    {
        [$fields, $cut] = Texts::parts(['title' => 'Hello', 'price' => 4, 'one' => str_repeat('é', 30000), 'two' => str_repeat('"', 19000), 'three' => str_repeat('c', 9000)]);

        $this->assertSame(['Hello', 4], [$fields['title'], $fields['price']]);
        $this->assertLessThanOrEqual(Texts::MOST, $this->letters($fields));
        $this->assertSame(['length' => 30000, 'next_from' => mb_strlen($fields['one'])], $cut['one']);
        $this->assertArrayNotHasKey('title', $cut);

        // No character is split, and past the end there is nothing.
        $this->assertSame('', str_replace('é', '', $fields['one']));
        $this->assertSame([['a' => ''], []], Texts::parts(['a' => 'abc'], 3));
        $this->assertSame([['a' => 'c'], []], Texts::parts(['a' => 'abc'], 2));
    }

    public function test_a_rich_text_keeps_its_words_apart()
    {
        $this->assertSame('Sour dough at 5 & 6 Friday', Texts::plain('<p>Sour</p><p>dough<br>at 5 &amp; 6</p> <b>Fri</b>day'));
    }
}
