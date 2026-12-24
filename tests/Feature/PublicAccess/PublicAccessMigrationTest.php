<?php

namespace Tests\Feature\PublicAccess;

use App\Models\Site;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Tests\TestCase;

/**
 * The settings of a site that was publishing before public access moved to
 * core. Compared without key order, which MySQL 8 changes in a JSON column.
 */
class PublicAccessMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_what_the_address_table_published_becomes_the_public_models()
    {
        $pages = ['model_id' => 2, 'path' => '', 'slug_field' => 'a', 'title_field' => 'b', 'published_field' => null, 'list' => false, 'home_slug' => 'home', 'label' => 'Pages'];
        $posts = ['model_id' => 3, 'path' => 'journal', 'slug_field' => 'c', 'title_field' => 'd', 'published_field' => 'e', 'list' => true, 'home_slug' => null, 'label' => 'Posts'];
        $settings = ['two_factor_roles' => [1], 'frontend' => ['routes' => [$pages, $posts]]];

        $site = Site::create(['name' => 'Demo', 'domains' => ['demo.test'], 'settings' => $settings]);
        $chosen = Site::create(['name' => 'Chosen', 'domains' => ['chosen.test'], 'settings' => [...$settings, 'public_access' => ['models' => [['model_id' => 3, 'published_field' => 'z']]]]]);
        $empty = Site::create(['name' => 'Empty', 'domains' => ['empty.test'], 'settings' => ['two_factor_roles' => [2]]]);
        $unset = Site::create(['name' => 'Unset', 'domains' => ['unset.test']]);

        $copy = require database_path('migrations/2026_12_25_110001_copy_published_switches_to_public_access.php');
        $copy->up();

        $models = [['model_id' => 2, 'published_field' => null], ['model_id' => 3, 'published_field' => 'e']];
        $this->assertEquals([...$settings, 'public_access' => ['models' => $models]], $site->refresh()->settings);
        $this->assertEquals([['model_id' => 3, 'published_field' => 'z'], ['model_id' => 2, 'published_field' => null]], $chosen->refresh()->settings['public_access']['models']);
        $this->assertSame(['two_factor_roles' => [2]], $empty->refresh()->settings);
        $this->assertNull($unset->refresh()->settings);

        // Running it again changes nothing.
        $copy->up();
        $this->assertEquals($models, $site->refresh()->settings['public_access']['models']);

        // The address table then gives up its copy, and gets it back when the change is undone.
        $drop = require database_path('migrations/2026_12_25_110002_drop_published_switch_from_site_addresses.php');
        $drop->up();
        $this->assertEquals([Arr::except($pages, 'published_field'), Arr::except($posts, 'published_field')], $site->refresh()->settings['frontend']['routes']);
        $drop->down();
        $this->assertEquals([...$settings, 'public_access' => ['models' => $models]], $site->refresh()->settings);

        $copy->down();
        $this->assertEquals($settings, $site->refresh()->settings);
    }
}
