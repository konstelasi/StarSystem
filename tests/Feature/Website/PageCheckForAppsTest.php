<?php

namespace Tests\Feature\Website;

use App\Access\Ability;
use App\AiApps\AiAppsSwitch;
use App\Entries\EntryManager;
use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\Schema\FieldSpec;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\MakesApiContent;
use Tests\Concerns\SpeaksMcp;
use Tests\Concerns\UsesStarDust;
use Tests\Concerns\WithWebsiteModule;
use Tests\TestCase;

/**
 * What a connected AI app is told about the pages of the site.
 */
class PageCheckForAppsTest extends TestCase
{
    use MakesApiContent, RefreshDatabase, SpeaksMcp, UsesStarDust, WithWebsiteModule;

    public function test_an_app_gets_the_findings_of_the_entry_form()
    {
        config(['starsystem.multisite' => true]);
        $this->loadWebsiteModule();

        $pages = $this->contentModel('pages', [
            new FieldSpec((string) Str::uuid(), 'slug', 'Slug', 'text', required: true, filterable: true),
            new FieldSpec((string) Str::uuid(), 'title', 'Title', 'text'),
            new FieldSpec((string) Str::uuid(), 'published', 'Published', 'checkbox', filterable: true),
            new FieldSpec((string) Str::uuid(), 'body', 'Body', 'rich_text'),
        ]);
        // Nothing gives its entries a page.
        $notes = $this->contentModel('notes', [new FieldSpec((string) Str::uuid(), 'title', 'Title', 'text')]);
        $this->drain();
        $this->serve($pages);
        // Kept in the settings of the site too, so it is set after them.
        app(AiAppsSwitch::class)->set(true);

        $fine = $this->add($pages, ['slug' => 'about', 'title' => 'About', 'published' => 1]);
        $wrong = $this->add($pages, ['slug' => 'draft', 'title' => 'Draft', 'published' => 0, 'body' => '<p><a href="/nowhere">Read</a> [Your phone number]</p>']);
        $note = $this->add($notes, ['title' => 'lorem ipsum']);
        $this->drain();

        $key = $this->keyFor([$pages->id => [Ability::ENTRIES_VIEW], $notes->id => [Ability::ENTRIES_VIEW]]);
        $check = fn (array $arguments) => $this->tool($key, 'check_pages', $arguments, "https://{$this->site->domains[0]}");
        $sentences = ['The link /nowhere leads to no page that visitors can open.', 'The page still says "[Your phone number]".'];

        $found = $check(['model' => 'pages']);
        $this->assertSame([2, 0, [$wrong], [$sentences]], [$found['checked'], $found['without_page'], array_column($found['site_content'], 'id'), array_column($found['site_content'], 'problems')]);
        $this->assertSame([], $check(['model' => 'pages', 'id' => $fine])['site_content']);

        // A model without an address has no pages, and neither has the trash.
        $all = $check(['model' => 'notes']);
        $this->assertSame([1, 1, []], [$all['checked'], $all['without_page'], $check(['model' => 'notes', 'id' => $note])['site_content']]);
        $entries = app(EntryManager::class);
        $entries->trash($pages, $entries->get($pages, $wrong));
        $this->assertSame([], $check(['model' => 'pages', 'id' => $wrong])['site_content']);
    }

    /** Gives the entries of the model a page each, at the root of the site. */
    private function serve(SchemaModel $model): void
    {
        $field = fn (string $key) => SchemaField::query()->where('model_id', $model->id)->where('key', $key)->sole()->id;
        $row = [
            'model_id' => $model->id, 'path' => '', 'slug_field' => $field('slug'), 'title_field' => $field('title'),
            'published_field' => $field('published'), 'list' => false, 'home_slug' => 'home', 'label' => 'Pages',
        ];

        $this->site->update(['settings' => [
            'frontend' => ['routes' => [$row], 'old_addresses' => []],
            'public_access' => ['models' => [$row]],
        ]]);
    }
}
