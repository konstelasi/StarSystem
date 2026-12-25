<?php

namespace Modules\Example;

use App\Entries\EntryChecks;
use App\Entries\EntryWritten;
use App\Modules\ModuleServiceProvider;
use App\Schema\FieldTypes\FieldTypes;
use App\Schema\SchemaGuards;
use App\Slots\DashboardSlot;

/**
 * The example module, with one of everything a module can attach.
 */
class ExampleServiceProvider extends ModuleServiceProvider
{
    public function boot(): void
    {
        // A field type, offered in the model builder.
        $this->app->make(FieldTypes::class)->add('example.rating', RatingType::class);

        // A check before an entry is saved, and a guard before a model changes.
        $this->app->make(EntryChecks::class)->add('example.title', TitleCheck::class);
        $this->app->make(SchemaGuards::class)->add('example.kept', KeptModelGuard::class);

        // A listener, which remembers the site each written entry belongs to.
        EntryWritten::listen(function (EntryWritten $event) {
            Activity::$saved[] = ['entry' => $event->entryId, 'site' => $event->model->tenant_id];
        });

        // A part on the dashboard, drawn by dist/components.js.
        DashboardSlot::add('example.notice', NoticePart::class);
    }
}
