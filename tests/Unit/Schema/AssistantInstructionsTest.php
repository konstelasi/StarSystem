<?php

namespace Tests\Unit\Schema;

use App\Schema\AssistantInstructions;
use App\Schema\FieldTypes\TypeCatalogue;
use App\Schema\ModelSchema;
use App\Schema\PastedSchema;
use App\Schema\SchemaDiff;
use Tests\TestCase;

class AssistantInstructionsTest extends TestCase
{
    public function test_the_example_is_a_model_that_an_import_accepts()
    {
        $schema = ModelSchema::fromJson(PastedSchema::clean(app(AssistantInstructions::class)->text()));

        $this->assertSame(['name', 'course', 'vegetarian'], array_column(array_map(fn ($field) => $field->toJson(), $schema->fields), 'key'));

        $empty = new ModelSchema($schema->slug, $schema->label);
        $this->assertSame([], app(SchemaDiff::class)->diff($empty, $schema)->toPreview()['errors']);
    }

    public function test_every_offered_type_is_named_and_a_link_is_not()
    {
        $text = app(AssistantInstructions::class)->text();
        $offered = array_keys(app(TypeCatalogue::class)->offered());

        $this->assertNotContains('relation', $offered);
        $this->assertStringNotContainsString("\nrelation:", $text);

        foreach ($offered as $key) {
            $this->assertStringContainsString("\n{$key}: ", $text);
        }
    }

    public function test_the_json_is_found_inside_an_answer()
    {
        $this->assertSame('{"a":"}"}', PastedSchema::clean("Sure.\n{\"a\":\"}\"}\nDone."));
        $this->assertSame('{"a":1}', PastedSchema::clean("See {this}:\n```json\n{\"a\":1}\n```\n"));
        $this->assertSame('no model here', PastedSchema::clean(' no model here '));
    }
}
