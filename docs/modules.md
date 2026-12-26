# Build your first module

This guide starts from an empty folder and ends with a page in the admin. You need a running StarSystem, a text editor and the account that installed it. There is nothing to build, so you can do it all over FTP.

A module is a folder in `modules/` with a `module.json` file in it, the manifest, which tells StarSystem what the module is and what it adds. The one made here is called Notes. It lists a few lines of text and lets you type more.

```text
modules/Notes/
├── module.json
├── src/
│   ├── NotesServiceProvider.php
│   └── NotesProps.php
└── dist/
    ├── notes.js
    └── notes.css
```

## Write the manifest

Create `modules/Notes/module.json`.

```json
{
    "name": "Notes",
    "slug": "notes",
    "version": "1.0.0",
    "description": "A page of short notes.",
    "author": "You",
    "requires": { "starsystem": "^0.1" },
    "provider": "Modules\\Notes\\NotesServiceProvider",
    "assets": "dist",
    "abilities": { "view": "See the notes" },
    "ui": 1,
    "pages": [
        {
            "key": "list",
            "title": "Notes",
            "icon": "file-text",
            "group": "Content",
            "ability": "view",
            "script": "notes.js",
            "style": "notes.css",
            "component": "NotesPage",
            "props": "Modules\\Notes\\NotesProps"
        }
    ]
}
```

`name` has to match the folder. `slug` is the module's name in addresses and permissions, so the permission `view` is known to StarSystem as `notes.view`. The [README](../README.md#admin-pages-from-a-module) in StarSystem's source code lists every key a page can have.

## Write the PHP

Classes in the `Modules\Notes` namespace are loaded from the module's `src/` folder, one class per file.

The provider is the class StarSystem starts the module with. This module needs nothing from it yet, so `src/NotesServiceProvider.php` is nearly empty.

```php
<?php

namespace Modules\Notes;

use App\Modules\ModuleServiceProvider;

class NotesServiceProvider extends ModuleServiceProvider {}
```

The second class gives the page its data. `src/NotesProps.php` implements `ModulePageProps`, and whatever `props()` returns reaches the page's component.

```php
<?php

namespace Modules\Notes;

use App\Modules\ModulePageProps;
use Illuminate\Http\Request;

class NotesProps implements ModulePageProps
{
    public function props(Request $request): array
    {
        return [
            'writer' => $request->user()->name,
            'notes' => ['Water the plants.', 'Send the invoice.'],
        ];
    }
}
```

StarSystem checks the page's permission before it calls this class. The data is sent to the browser, so return only what that person may see.

## Write the page

`dist/notes.js` is a JavaScript module that the browser runs as it is. It can't `import` Vue or any component, because StarSystem already has them loaded and hands them over on `window.StarSystem`. The export name matches `component` in the manifest.

```js
const { h, ref } = window.StarSystem.Vue;
const { Head } = window.StarSystem.inertia;
const { Button, Input, PageBody, PageHeader } = window.StarSystem.ui;

export const NotesPage = {
    props: ['writer', 'notes'],

    setup(props) {
        const added = ref([]);
        const text = ref('');

        const add = (event) => {
            event.preventDefault();

            if (text.value.trim() !== '') {
                added.value.push(text.value.trim());
                text.value = '';
            }
        };

        return () => [
            h(Head, { title: 'Notes' }),
            h(PageBody, null, () => [
                h(PageHeader, {
                    title: 'Notes',
                    description: `Signed in as ${props.writer}.`,
                }),
                h(
                    'ul',
                    { class: 'notes-list' },
                    [...props.notes, ...added.value].map((note) =>
                        h('li', note),
                    ),
                ),
                h('form', { class: 'notes-form', onSubmit: add }, [
                    h(Input, {
                        modelValue: text.value,
                        'onUpdate:modelValue': (value) => (text.value = value),
                        'aria-label': 'New note',
                    }),
                    h(Button, { type: 'submit' }, () => 'Add note'),
                ]),
            ]),
        ];
    },
};
```

Notes typed here are lost when you leave the page. Keeping them takes a route and somewhere to store them, which this guide leaves out.

A page can't use StarSystem's utility classes, so `dist/notes.css` holds its own. The colour variables follow the admin's light and dark themes.

```css
.notes-list {
    border: 1px solid var(--border);
    border-radius: var(--radius);
    padding: 0.5rem 1rem;
}

.notes-form {
    display: flex;
    gap: 0.5rem;
    max-width: 32rem;
}
```

## Turn it on

1. Sign in with the account that installed StarSystem and open **Modules**.
2. Press **Turn on** beside Notes and type your password if asked.
3. Open **Notes** in the sidebar, under Content. Its address is `/admin/pages/notes/list`.

Administrators see the page at once. Any other role needs **See the notes**, which the Roles page now lists under Notes.

## Keys that say what a module adds

`module.json` also takes these keys. StarSystem reads them before any of your PHP runs, so the owner can see what a module does.

| Key           | What it holds                                                                                                                                  |
| :------------ | :--------------------------------------------------------------------------------------------------------------------------------------------- |
| `manifest`    | The version of this format, `1` when you leave it out.                                                                                         |
| `points`      | The extension points you attach to, from `entry_written`, `entry_check`, `model_guard`, `view_slot`, `block_type` and `page_check`, each once. |
| `field_types` | Up to 20 field types you add, each a short name and a label, such as `{"rating": "Rating"}`.                                                   |
| `tools`       | Up to 10 tools for connected AI apps, as [A tool for AI apps](#a-tool-for-ai-apps) sets out.                                                   |

A module with `field_types` or the point `view_slot` needs `assets` and `ui`, as one with `pages` does. A key StarSystem doesn't know is ignored, and the Modules page names it, so check there if something you wrote has no effect.

## Attach to StarSystem

A module attaches code to an extension point while it loads, in its provider's `boot()` method. List the point under `points` in `module.json` first. A module that attaches to a point it doesn't list is turned off, and the Modules page says why.

What you attach has a key that starts with your slug, such as `notes.check`, and a key can be taken only once. Lower numbers run first, and the number is 10 unless you give another.

### An entry check

List `entry_check` under `points`. The check is asked before an entry is created, updated or restored from the trash, whether a person, an import, an API key or a connected AI app does it. It isn't asked before an entry is trashed or deleted.

```php
use App\Entries\EntryCheck;
use App\Entries\EntryChecks;
use App\Entries\EntryToCheck;

class TitleCheck implements EntryCheck
{
    public function problems(EntryToCheck $entry): array
    {
        $title = $entry->fields['title'] ?? '';

        return $title === 'Untitled' ? ['title' => ['Give it a real title.']] : [];
    }
}

// In your provider's boot():
$this->app->make(EntryChecks::class)->add('notes.title', TitleCheck::class);
```

| Property  | What it holds                                                                       |
| :-------- | :---------------------------------------------------------------------------------- |
| `model`   | The entry's model, with `id`, `slug`, `label`, `tenant_id` (its site) and `fields`. |
| `fields`  | The values to be saved, by field key.                                               |
| `entryId` | The entry's id, or `null` for a new one.                                            |
| `stored`  | The values as they stand, or `null` for a new entry.                                |
| `by`      | The id of the account saving it, or `null` when no account is.                      |

Answer with a list of sentences under each field's key, and under `''` for the whole entry. An empty array lets the save through. If your check throws or answers in another shape, nothing is saved and the person reads that your module could not check it.

### A page check

List `page_check` under `points`. StarSystem has no pages of its own, so a module that draws a page for an entry can say what a visitor would trip over there. A connected AI app asks with its `check_pages` tool, which it is offered only while some module has added a check.

```php
use App\Entries\ChecksPage;
use App\Entries\EntryManager;
use App\Entries\PageChecks;
use App\Models\SchemaModel;

class NotesPageCheck implements ChecksPage
{
    public function __construct(private readonly EntryManager $entries) {}

    public function problems(SchemaModel $model, int $entryId): ?array
    {
        $entry = $model->slug === 'notes' ? $this->entries->get($model, $entryId) : null;

        if ($entry === null || $this->entries->isTrashed($entry)) {
            return null;
        }

        return str_contains((string) ($entry->fields['body'] ?? ''), 'TODO') ? ['The page still says TODO.'] : [];
    }
}

// In your provider's boot():
$this->app->make(PageChecks::class)->add('notes.page', NotesPageCheck::class);
```

Answer with a list of sentences, an empty list when nothing is wrong, or `null` when your module draws no page for the entry. StarSystem asks only about entries the caller may read, and only to report, so a check can't stop a save. If your check throws or answers in another shape, the app reads that the check failed.

### A tool for AI apps

A module can answer what entries can't, such as how many loaves are left in the shop. List each such tool under `tools` in `module.json` and add its class from your provider. Nothing goes under `points`.

```json
"abilities": { "see_stock": "See the stock" },
"tools": {
    "look_up_stock": {
        "title": "Look up stock",
        "description": "Gives how many of one product are in the shop right now. Use it when the person asks whether something is available. It takes the product code and does not search by name.",
        "ability": "see_stock",
        "does": "reads",
        "arguments": {
            "code": { "type": "string", "description": "The product code, such as BREAD-01.", "maxLength": 40, "required": true }
        }
    }
}
```

```php
use App\AiApps\Tools\AiTool;
use App\AiApps\Tools\ModuleTools;
use App\AiApps\Tools\ToolCall;
use App\AiApps\Tools\ToolRefused;
use Illuminate\Support\Facades\DB;

class StockTool implements AiTool
{
    public function answer(ToolCall $call): array
    {
        $left = DB::table('mod_shop_stock')
            ->where('site_id', $call->siteId)
            ->where('code', $call->arguments['code'])
            ->value('amount');

        if ($left === null) {
            throw new ToolRefused('No product has this code.', 'code');
        }

        return ['code' => $call->arguments['code'], 'in_shop' => (int) $left];
    }
}

// In your provider's boot():
$this->app->make(ModuleTools::class)->add('shop.look_up_stock', StockTool::class);
```

A connected app knows this tool as `shop-look_up_stock`, your slug, a hyphen and the short name, at most 40 characters together. No key can use it until a person ticks it, on the key's page or when connecting an app, and that person needs the permission of yours that `ability` names. Adding a tool you didn't list turns the module off.

| Key           | What it holds                                                                                                          |
| :------------ | :--------------------------------------------------------------------------------------------------------------------- |
| `title`       | Up to 60 characters.                                                                                                   |
| `description` | 20 to 1,000 characters. The app's language model decides from it when to use the tool.                                 |
| `ability`     | One of the names under `abilities`.                                                                                    |
| `does`        | `reads`, `changes` or `publishes`, the last when visitors see the change. There is no default.                         |
| `arguments`   | Up to 10, by name. Each has a `type` and a `description` of up to 300 characters, and `required` when it must be sent. |

| `type`    | It also takes                                                                                    |
| :-------- | :----------------------------------------------------------------------------------------------- |
| `string`  | `enum`, `minLength`, `maxLength` (500 when you leave it out, at most 20,000)                     |
| `integer` | `minimum`, `maximum`                                                                             |
| `boolean` |                                                                                                  |
| `array`   | `items` (one of the three types above with its limits), `minItems`, `maxItems` (50, at most 100) |

There is no type for a number with decimals, so take an amount of money in cents. Any key StarSystem doesn't know inside a tool is refused, because a misspelt limit would leave an input unchecked. Titles and descriptions are plain text on one line. They can't hold a word joined by underscores unless it is one of the tool's arguments, so that no description sends an app to another tool.

`answer()` gets a `ToolCall`.

| On `$call`                | What it gives                                                                           |
| :------------------------ | :-------------------------------------------------------------------------------------- |
| `siteId`                  | The site the call is for.                                                               |
| `by`                      | The id of the account the key acts as.                                                  |
| `arguments`               | What the app sent, checked. One it left out is absent.                                  |
| `entries($model, $query)` | One page of entries, as the content API gives them, and as far as the key may see them. |
| `entry($model, $id)`      | One entry, the same way.                                                                |
| `secondsLeft()`           | What is left of 10 seconds.                                                             |

Return arrays, texts, numbers, booleans and null. An object, such as an Eloquent row, is refused, and so is an answer of more than 39,000 characters, so give back only what the question needs and page a long list with an argument. To say no, throw `ToolRefused` with a sentence and, when one argument was wrong, its name. The app reads all of it as material from your site, never as words of StarSystem. Anything else you throw is noted on the Modules page and the app learns only that the tool failed.

Some rules StarSystem can't enforce, because a module is PHP and can do whatever PHP can. It doesn't check that a tool marked `reads` only reads, and it can't stop one that hangs, so these are yours to keep.

- Say in `does` what the tool really does. A tool that publishes is offered only to a key that may publish.
- Change only your module's own records. Entries are changed with StarSystem's own tools, where drafts, history and limits hold.
- Read entries with `$call`. `EntryManager` would skip what the key may see.
- Put `$call->siteId` in every query of your own.
- Delete nothing for good, and never touch people, roles or keys.
- Treat an argument as you would a field of a form.
- Look at `secondsLeft()`, and give any call to another service a timeout.

One key can call the tools of modules 30 times in a minute. A tool that changes or publishes also counts among what the app may save, and shows on the key's page.

Changing a tool's title, description, inputs, `ability` or `does`, even to fix a typo, switches it off on every site until a person allows it again. A change in your PHP alone goes unnoticed. Set `requires.starsystem` to the version you build against, since an older StarSystem has no `ModuleTools` and turns your module off.

### A listener for saved entries

List `entry_written` under `points`. Your code is called after an entry is stored, in the same request. It can't stop or change the write.

```php
use App\Entries\EntryWritten;

// In your provider's boot():
EntryWritten::listen(function (EntryWritten $event) {
    // $event->model, $event->entryId, $event->change, $event->by
});
```

`change` is an `App\Entries\EntryChange`, one of `created`, `updated`, `trashed`, `restored` and `deleted`. A later version may add one, so ignore what you don't know. `by` is `null` when no account did it, such as the daily emptying of the trash. The values aren't included. Read them with `App\Entries\EntryManager::get()` when you need them, and the site is `$event->model->tenant_id`.

A listener that saves an entry is heard again. After 5 writes nested this way StarSystem stops announcing and logs it. Deleting a whole model doesn't announce its entries. Keep a listener quick and put slow work, such as sending mail, on the queue.

### A model guard

List `model_guard` under `points`. The guard is asked when the model builder shows what a save will do, when it saves, when a model is imported or copied, and before a model is deleted.

```php
use App\Models\SchemaModel;
use App\Schema\ModelToCheck;
use App\Schema\SchemaGuard;
use App\Schema\SchemaGuards;

class NotesGuard implements SchemaGuard
{
    public function errors(ModelToCheck $change): array
    {
        return [];
    }

    public function deleteProblem(SchemaModel $model): ?string
    {
        return $model->slug === 'notes' ? 'The Notes module uses this model. Switch the module off first.' : null;
    }
}

// In your provider's boot():
$this->app->make(SchemaGuards::class)->add('notes.kept', NotesGuard::class);
```

`errors()` answers a list of problems, each with `message` and with `field_uuid`, which is `null` for a problem with the whole model. `$change->current` is the model as saved, or `null` for a new one, and `$change->desired` is the model as it would become. Say in each sentence what depends on the model and where to undo that. If the guard throws, nothing is saved or deleted.

### A part on an admin page

List `view_slot` under `points` and set `assets` and `ui`. There are three places.

| Class in `App\Slots` | Where the part shows                              | What the slot holds                                    |
| :------------------- | :------------------------------------------------ | :----------------------------------------------------- |
| `DashboardSlot`      | On the dashboard                                  | nothing                                                |
| `EntryListSlot`      | Above a model's list of entries, not in its trash | `model`                                                |
| `EntryFormSlot`      | Beside the form of an entry                       | `model` and `entryId`, which is `null` for a new entry |

The column beside an entry form is 20rem wide on a large screen. A part that needs more room, such as the page shown beside the form, sets the CSS property `--entry-beside` on `document.documentElement` to a column width such as `minmax(28rem, 50%)`, and removes it when it closes or goes away. The column is as tall as the form, so a `position: sticky` box in it stays in view.

```php
use App\Models\User;
use App\Slots\DashboardSlot;
use App\Slots\Slot;
use App\Slots\SlotPart;

class CountPart implements SlotPart
{
    public function script(): string
    {
        return 'notes.js';
    }

    public function component(): string
    {
        return 'NoteCount';
    }

    public function props(Slot $slot, User $user): ?array
    {
        return $user->can('notes.view') ? ['count' => 2] : null;
    }
}

// In your provider's boot():
DashboardSlot::add('notes.count', CountPart::class);
```

The script exports the component under the name `component()` gives, built like a page's script. Return `null` to show nothing. Anyone who can open the page sees the part, so check there what this person may see. A part that throws is left out, the page opens without it, and the Modules page shows why.

### A field type

List the type under `field_types` in `module.json` and set `assets` and `ui`. No entry under `points` is needed. The type's key is your slug, a dot and the listed name.

```php
use App\Schema\FieldTypes\FieldTypes;

$this->app->make(FieldTypes::class)->add('notes.rating', RatingType::class);
```

The class extends `App\Schema\FieldTypes\FieldType`. It answers `key()`, `label()`, `icon()`, `category()` and `storage()`, and these three as well.

| Method                    | Answers                                                                      |
| :------------------------ | :--------------------------------------------------------------------------- |
| `script()`                | The built `.js` file in your assets folder that draws the field.             |
| `component()`             | The name that file exports the component under.                              |
| `text($value, $settings)` | The value as one line of plain text, for the list of entries and for themes. |

The component receives `field`, `modelValue`, `error` and `disabled`, and emits `update:modelValue`. A new entry starts it at the field's `default` setting or `null`. A type that throws, or names no script or component, is left out, and the Modules page shows why.

### Add a block type

A block is one piece of a page, such as a large title with a picture, that an editor adds to a field of blocks. List `block_type` under `points`, and give each type a key that starts with your slug and a dot.

```php
use App\Blocks\BlockField;
use App\Blocks\BlockType;

class OpeningHoursBlock extends BlockType
{
    public function key(): string
    {
        return 'notes.opening_hours';
    }

    public function label(): string
    {
        return 'Opening hours';
    }

    public function description(): string
    {
        return 'The days and hours, one line each.';
    }

    public function icon(): string
    {
        return 'calendar';
    }

    public function fields(): array
    {
        return [
            new BlockField('title', 'Heading', 'text'),
            new BlockField('hours', 'Hours', 'textarea', required: true),
        ];
    }

    public function template(): ?string
    {
        return dirname(__DIR__).'/views/opening_hours.blade.php';
    }
}

// In your provider's boot():
$this->app->make(BlockTypes::class)->add('notes.opening_hours', OpeningHoursBlock::class);
```

`BlockTypes` is `App\Blocks\BlockTypes`. The template is `views/opening_hours.blade.php` in your module, and it gets `$block`, as a theme's template does (see [Make a theme](themes.md)).

```blade
@if ($block->has('title'))
    <h2>{{ $block->text('title') }}</h2>
@endif
<p class="multiline">{{ $block->text('hours') }}</p>
```

A value has one of the types `text`, `textarea`, `rich_text`, `url`, `number`, `select`, `checkbox` and `file`, with the settings a field of that type takes. A theme can draw the block its own way in `views/blocks/notes/opening_hours.blade.php`, since a dot in the key is a folder there. `offered(Site $site)` can answer false to keep the type off the list of blocks an editor of that site may add, and `suggested()` can answer false to keep AI help from proposing it, for a type whose texts are settings rather than words for the page. A type that throws, or whose key doesn't start with your slug, is left out, and the Modules page shows why. Turning your module off keeps the blocks already made, which visitors no longer see until it is on again. A block whose template fails is left out of its page, which stays up, and the Modules page shows why.

## Keep records of your own

Content belongs in entries. For anything else a module can make tables with Laravel migrations in `database/migrations/`. They run when the module is turned on and when an update is applied.

A table's name starts with `mod_`, your slug and an underscore, such as `mod_notes_drafts`, with hyphens in the slug written as underscores. A migration that makes any other table is stopped before the table exists, and the module stays off. Name the migration files after your module as well, because all migrations share one list. A module whose migration has the same file name as one of StarSystem, or of a module that was turned on before, is refused. In a table whose rows belong to a site, keep that site's id in a column and filter by it.

## Give it to someone else

Zip the `Notes` folder itself, so that everything in the zip sits under `Notes/`, and they add it with **Upload module** on the Modules page. To update it, raise `version` and send a new zip. The zip can hold up to 5,000 files, 100 MB unpacked, and no links. Hidden files, `web.config` and `php.ini` are left out.

If your module uses libraries, run `composer install --no-dev` in its folder before you zip it, so the zip carries `vendor/`. StarSystem loads them after its own, so where both have a library, StarSystem's copy is used. Two modules that carry the same library also share one copy. Give your libraries a namespace of their own with a tool such as PHP-Scoper to avoid that.

For people who run Composer, publish the same folder as a package with this in its `composer.json`.

```json
{
    "name": "you/starsystem-notes",
    "type": "starsystem-module",
    "autoload": { "psr-4": { "Modules\\Notes\\": "src/" } }
}
```

After `composer require you/starsystem-notes` the module is on the Modules page, turned off like any new one. Composer updates and removes it from then on. An install with such modules is also updated with Composer, and the Updates page refuses to do it.

## Saving from a page

A page saves through an address the module adds itself, under `admin/pages/{slug}/`. The `module-admin` middleware group asks for a signed-in member of the site, and `can()` adds one of the module's permissions. This goes in the provider.

```php
public function boot(): void
{
    Route::middleware(['module-admin', $this->can('view')])
        ->post('admin/pages/notes/add', function (Request $request) {
            $request->validate(['text' => ['required', 'string', 'max:200']]);

            // Keep the note here, for the current site only.

            return back();
        });
}
```

On the page, `useForm` from `window.StarSystem.inertia` sends to it, and `form.errors` holds what validation refused. A module that changes something should declare a second permission for that and ask for it here.

Put `LeaveGuard` from `window.StarSystem.ui` on the page with `dirty` set to `form.isDirty`. It draws nothing, and asks before someone leaves the page with changes that aren't saved.

## When something is wrong

| What you see                                       | Where to look                                                                                                                                                                                                                                             |
| :------------------------------------------------- | :-------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| The Modules page shows a problem beside Notes      | The message names the key in `module.json` or the class that is wrong.                                                                                                                                                                                    |
| The module switched itself off                     | Its provider threw an error. The Modules page shows it.                                                                                                                                                                                                   |
| The page says it could not load its data           | `NotesProps` threw an error, which is in `storage/logs`.                                                                                                                                                                                                  |
| The page says it could not be loaded               | The script failed. The browser's console shows why.                                                                                                                                                                                                       |
| A change to `notes.js` or `notes.css` doesn't show | The address of each file changes when the file does, so reload the page. If it still shows the old one, check that the file on the server is the new one.                                                                                                 |
| The whole admin fails                              | Create an empty file named `safe-mode` in `storage/`. Only the modules that ship with StarSystem load until you delete it. Write `all` into the file to stop those too. `STARSYSTEM_SAFE_MODE=true` and `STARSYSTEM_SAFE_MODE=all` in `.env` do the same. |

## Building with Vite

For a page with Vue single-file components, `resources/js/module-kit/vite.ts` in the StarSystem source is a Vite plugin that lets your code `import` from `vue`, `@inertiajs/vue3` and `@starsystem/ui` as usual. Build an ES module into the `assets` folder and ship the built files, since the host never builds anything.
