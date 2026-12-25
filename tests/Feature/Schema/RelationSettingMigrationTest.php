<?php

namespace Tests\Feature\Schema;

use App\Models\SchemaChange;
use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\Models\Site;
use App\Sites\CurrentSite;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Compared without key order, which MySQL 8 changes in a JSON column.
 */
class RelationSettingMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_link_setting_becomes_the_target_setting_and_back()
    {
        $site = Site::create(['name' => 'Demo', 'domains' => ['demo.test']]);
        app(CurrentSite::class)->set($site);
        $model = SchemaModel::create(['tenant_id' => $site->id, 'stardust_model_id' => 990001, 'slug' => 'posts', 'label' => 'Posts']);
        $old = ['link' => ['model' => 7, 'label_field' => (string) Str::uuid()], 'multiple' => true];
        $new = ['target' => $old['link'], 'multiple' => true];
        $field = fn (string $key, string $type, array $settings) => SchemaField::create(['id' => (string) Str::uuid(), 'tenant_id' => $site->id, 'model_id' => $model->id, 'key' => $key, 'label' => $key, 'type' => $type, 'settings' => $settings]);
        $relation = $field('author', 'relation', $old);
        $other = $field('site', 'text', ['link' => 'left alone']);
        $change = fn (string $op, array $payload, string $status) => SchemaChange::create(['tenant_id' => $site->id, 'batch' => (string) Str::uuid(), 'model_id' => $model->id, 'op' => $op, 'payload' => $payload, 'status' => $status]);
        $add = $change('add', ['field' => ['type' => 'relation', 'settings' => $old]], SchemaChange::FAILED);
        $metadata = $change('metadata', ['fields' => ['a' => ['settings' => $old]]], SchemaChange::BLOCKED);
        $retype = $change('retype', ['settings' => $old], SchemaChange::PENDING);
        $done = $change('add', ['field' => ['settings' => $old]], SchemaChange::DONE);

        $migration = require database_path('migrations/2026_12_25_170001_rename_the_link_setting_of_relation_fields.php');
        $migration->up();

        $this->assertEquals($new, $relation->refresh()->settings);
        $this->assertEquals(['link' => 'left alone'], $other->refresh()->settings);
        $this->assertEquals($new, $add->refresh()->payload['field']['settings']);
        $this->assertEquals($new, $metadata->refresh()->payload['fields']['a']['settings']);
        $this->assertEquals($new, $retype->refresh()->payload['settings']);
        $this->assertEquals($old, $done->refresh()->payload['field']['settings']);

        $migration->down();

        $this->assertEquals($old, $relation->refresh()->settings);
        $this->assertEquals($old, $retype->refresh()->payload['settings']);
    }
}
