<?php

namespace Tests\Unit\Entries;

use App\Entries\AddressFill;
use App\Models\SchemaField;
use App\Models\SchemaModel;
use Tests\TestCase;

class AddressFillTest extends TestCase
{
    private const TITLE = '00000000-0000-4000-8000-000000000001';

    private const SLUG = '00000000-0000-4000-8000-000000000002';

    private const CODE = '00000000-0000-4000-8000-000000000003';

    /**
     * address.test.ts checks the same list in the browser's language, so what
     * a person sees while typing is what the server would make.
     */
    public function test_a_text_becomes_the_address_the_form_shows()
    {
        foreach (json_decode((string) file_get_contents(base_path('tests/Fixtures/addresses.json')), true) as $case) {
            $this->assertSame($case['address'], AddressFill::address($case['text'], $case['most'] ?? AddressFill::MOST), $case['text']);
        }
    }

    public function test_only_an_empty_field_is_filled_in()
    {
        $model = $this->model();

        $this->assertSame(['title' => 'Roti sobek', 'slug' => 'roti-sobek', 'code' => 'roti'], AddressFill::fill($model, ['title' => 'Roti sobek']));
        $this->assertSame(['title' => 'Roti sobek', 'slug' => 'bread', 'code' => 'bread'], AddressFill::fill($model, ['title' => 'Roti sobek', 'slug' => 'bread', 'code' => null]));
        $this->assertSame(['title' => ['x']], AddressFill::fill($model, ['title' => ['x']]));
        $this->assertSame([], AddressFill::fill($model, []));
    }

    /**
     * The code comes from the slug, listed before it, which comes from the title.
     */
    private function model(): SchemaModel
    {
        $field = fn (string $id, string $key, array $settings = []) => (new SchemaField)->forceFill(['id' => $id, 'key' => $key, 'type' => 'text', 'settings' => $settings]);

        return (new SchemaModel)->setRelation('fields', collect([
            $field(self::TITLE, 'title'),
            $field(self::CODE, 'code', ['fill_from' => self::SLUG, 'max_length' => 5]),
            $field(self::SLUG, 'slug', ['fill_from' => self::TITLE]),
        ]));
    }
}
