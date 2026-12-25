<?php

namespace Modules\Example;

use App\Hooks\Hook;
use App\Models\Site;
use App\Modules\ModuleServiceProvider;
use App\Schema\FieldTypes\FieldTypes;

/**
 * The example module: one field type, one action and one view slot.
 */
class ExampleServiceProvider extends ModuleServiceProvider
{
    public function boot(): void
    {
        // A field type, offered in the model builder.
        $this->app->make(FieldTypes::class)->add('example.rating', RatingType::class);

        // An action: remembers which site each saved entry belonged to.
        Hook::addAction('backend.entries:saved', function (int $entryId, ?Site $site) {
            Activity::$saved[] = ['entry' => $entryId, 'site' => $site?->id];
        });

        // A view slot: a notice on the modules page, from dist/components.js.
        $this->addToSlot('backend.view:modules:index', 'ExampleNotice', fn (array $context, ?Site $site) => [
            'message' => "Example {$this->module->version} is running on {$site?->name}.",
        ]);
    }
}
