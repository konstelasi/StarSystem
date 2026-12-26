# Make a theme

A theme decides how a site's public pages look. It is a folder of templates and styles that you copy into `themes/` with a file manager or over FTP, and then choose on the **Website** page in the admin.

A template is a Blade file, which is HTML with PHP in it. It runs on your server and can do anything StarSystem can, so use a theme only if you trust whoever wrote it. That is also why StarSystem has no page that uploads one.

## Start from a copy

Copy `themes/default` under a new name and change the copy. Leave the original as it is. It is what your site shows when your theme can't be used, and an update keeps a changed `themes/default` as yours, so you would stop getting its fixes.

The folder's name is made of lowercase letters, digits and dashes, such as `my-theme`, and has at most 64 characters.

## What goes in the folder

```text
themes/my-theme/
├── theme.json
├── views/
│   ├── layout.blade.php
│   ├── home.blade.php
│   ├── entry.blade.php
│   ├── list.blade.php
│   └── 404.blade.php
└── assets/
    └── style.css
```

`theme.json` needs `name` (at most 100 characters), `version` such as `1.0.0` and `requires.starsystem`, the versions of StarSystem the theme works with. `description` and `author` are optional. The Website page shows them where it lists themes to choose from, so with one theme installed it usually shows only the name. A theme that asks for `^0.1` works with every 0.1 release and not with 0.2, so raise it once you have tried the theme on a newer one.

| Template | Shown for                         | Variables of its own                                       |
| :------- | :-------------------------------- | :--------------------------------------------------------- |
| `home`   | The address `/`                   | `$entry`, or null when there is no home page entry to show |
| `entry`  | One entry                         | `$entry`, `$model`                                         |
| `list`   | A model's list, 12 entries a page | `$entries`, `$model`, `$route`, `$next`                    |
| `404`    | An address with nothing at it     | none                                                       |

These four are what StarSystem asks for. `layout` isn't one of them, but the others can share it with `@extends('theme::layout')`. Any file in `views/` can be included the same way, so `views/partials/card.blade.php` is `theme::partials.card`.

To give one model its own look, add `entry-posts.blade.php` or `list-posts.blade.php`, where `posts` is the model's address name. StarSystem uses it for that model and the plain one for the others.

## What every template gets

| Variable               | What it holds                                                                                                                                                                                                                                    |
| :--------------------- | :----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `$site['name']`        | The site's name                                                                                                                                                                                                                                  |
| `$site['locale']`      | The language code, such as `en`                                                                                                                                                                                                                  |
| `$site['url']`         | The home page's address                                                                                                                                                                                                                          |
| `$site['logo']`        | The logo as a file, or null when there is none                                                                                                                                                                                                   |
| `$site['color']`       | The main color, or null when the owner chose none                                                                                                                                                                                                |
| `$menu`                | A list of links, each with `label`, `url` and `current`. It holds Home, then the pages of the model with no address that have the menu box ticked, then each model with a list. The Website page can put everything after Home in another order. |
| `$business`            | The business details from the Website page, described below                                                                                                                                                                                      |
| `$contact`             | The contact form, ready to print with `{{ $contact }}`, on the page the owner put it on. Empty on every other page, and where a Contact form block holds the form.                                                                               |
| `$page['head']`        | The `<title>`, the browser tab's icon and every tag that search engines and link previews read, ready to print inside `<head>`                                                                                                                   |
| `$page['title']`       | The page's title on its own, already in `head`                                                                                                                                                                                                   |
| `$page['description']` | The summary for search engines, which can be empty and is already in `head`                                                                                                                                                                      |
| `$page['url']`         | The page's own address, empty on the 404 page                                                                                                                                                                                                    |
| `$theme`               | The theme. `$theme->assetUrl('style.css')` gives a file's address and `$theme->has('partials.card')` says whether a template exists                                                                                                              |

`$model` has `slug` and `label`. `$route` has `label`, the list's heading, `path`, and `newest_first`, which is false when the Website page orders the list by one of the model's fields. `$next` is the address of the next page of a list, or null on the last one.

`$business` holds `address`, `phone`, `email` and `hours`, each an empty string when the owner gave none, and `links`, a list of social profiles with `label` and `url`. `address` and `hours` can have several lines. `phone_url` and `email_url` are `tel:` and `mailto:` addresses, empty when what was typed isn't a phone number or an email address, so print the text on its own then. The structured data in `$page['head']` already has these details.

The logo is a picture with the same properties as any file, and its `alt` is the site's name. The Website page takes any picture for it, so size it in your styles.

`$site['color']` prints as `#rrggbb`, the color as chosen. That color can be hard to read on your background, so for text ask `$site['color']->on('#ffffff')` with your background's color. It gives the color itself when the contrast reaches 4.5 to 1, and otherwise a darker or lighter shade that does. The same shade works behind text of the background's color, such as on a button.

```blade
@if ($site['color'])
    <style>a { color: {{ $site['color']->on('#ffffff') }}; }</style>
@endif
```

## An entry

`$entry` and each item of `$entries` have five properties, `id`, `url`, `title`, `createdAt` and `changedAt`, the time of the last save, which can be null. Everything else you ask for by the field's key, which you set in the model builder.

| Method                              | What you get                                                                                                                      |
| :---------------------------------- | :-------------------------------------------------------------------------------------------------------------------------------- |
| `has('price')`                      | Whether there is something to show. An unticked box gives false, the number 0 gives true.                                         |
| `text('price')`                     | The value as plain text. A choice gives its label and several values are joined with commas.                                      |
| `html('body')`                      | Rich text with unsafe markup removed, or the finished [blocks](#blocks), to print with `{!! !!}`. Other fields come back escaped. |
| `raw('price')`                      | The value as it is stored                                                                                                         |
| `href('website')`                   | The address of a URL field when a page may link to it, else an empty string                                                       |
| `date('starts', 'j F Y')`           | A date field written out in the site's language and time zone                                                                     |
| `created('j F Y')`                  | The day the entry was made                                                                                                        |
| `listedDate()`                      | The date to show in a list, which is the day made, or the ordering date, or an empty string for a list ordered by anything else   |
| `description()`                     | A short plain text about the entry, from the field chosen on the Website page, else the start of its first long text              |
| `ownDescription()`                  | The same from the chosen field only, or an empty string, for a list                                                               |
| `picture()`                         | The picture that link previews show, as a file, or null                                                                           |
| `file('photo')`, `files('photo')`   | The first file or all of them                                                                                                     |
| `link('author')`, `links('author')` | The linked entries that visitors may see                                                                                          |
| `fields()`                          | Every field to show in a loop, each with `key`, `label`, `type`, `value` and `part`                                               |
| `blocks('content')`                 | The blocks of a blocks field, each as described under [Blocks](#blocks)                                                           |
| `leads()`                           | Whether the page starts with a hero, whose title is then the main heading                                                         |

`fields()` leaves out the title, the address, hidden fields, the box that publishes an entry and the box that puts it in the menu. `has()`, `text()` and `raw()` still answer for those two boxes. `part` is `description` or `picture` for the field the Website page chose for that, and null for the rest. The default theme prints those two without their label. It loops over `fields()` and includes `views/fields/` by type, such as `fields/rich_text.blade.php`. That is how that theme is built, and yours can print fields one by one.

A file has `url`, `name`, `mime`, `alt` and `isImage`. A picture also has `srcset`, its smaller copies for the attribute of that name, and `width` and `height` in pixels. Give the `<img>` a `sizes` and a `width` along with `srcset`, or a small picture is stretched. `srcset` is empty and the two sizes are null when StarSystem doesn't know them, so check before you print them. A linked entry has `id`, `title` and `url`, which is null when its model has no address on the site.

Print values with `{{ }}`, which escapes them. Keep `{!! !!}` for `html()`.

## Blocks

A blocks field holds a page made of pieces, such as a large title with a picture, then text, then a row of photos. StarSystem draws each block with a plain template of its own, so your theme shows all of them without doing anything. `$entry->html('content')` gives the finished blocks and `$entry->text('content')` their words. A hidden block never reaches a template.

A page that starts with a hero has its main heading there. Pass `$entry->leads()` as the second argument of `html()`, and leave out your own `<h1>` when it is true.

```blade
@if (! $entry->leads())
    <h1>{{ $entry->title }}</h1>
@endif
{!! $entry->html('content', $entry->leads()) !!}
```

To draw a type your own way, add a template to `views/blocks/`. The name is the type's key, such as `hero`, `text`, `picture` or `gallery`, so `views/blocks/hero.blade.php` draws every hero. It gets `$block`, `$site`, `$theme` and `$business`, and nothing else of the page. StarSystem wraps what it prints in `<div id="block-…" class="block block--hero">`.

`$block` has `id`, `type`, `label` and `leads`, which is true for the hero at the top of the page. Ask for its values by key with `has()`, `text()`, `html()`, `raw()`, `file()`, `files()` and `fields()`, as on an entry. `href('button_link')` gives the address when a page may link to it, else an empty string. That is a full web address, a path on this site such as `/contact`, or a `tel:` or `mailto:` address that calls or writes. A `tel:` address holds the number alone, such as `tel:+62274123456`, since spaces, dots, dashes and brackets typed into it are taken out when it is saved, and `mailto:` takes one email address with at most a subject after it, such as `mailto:hello@example.com?subject=Order`, which is stored percent-encoded. A field accepts `/contact`, `tel:` and `mailto:` only when "Allow an address on this site" is ticked, as it is for the hero's button. `linkText('button_link')` gives the words for that link.

A hero at the top of a page is told so by `leads`, and its title has to be the `<h1>` then, since the page prints no other.

```blade
@if ($block->leads)
    <h1>{{ $block->text('title') }}</h1>
@else
    <h2>{{ $block->text('title') }}</h2>
@endif
@if ($picture = $block->file('picture'))
    <img src="{{ $picture->url }}" alt="{{ $picture->alt }}">
@endif
```

| Type               | Values                                                                                                     |
| :----------------- | :--------------------------------------------------------------------------------------------------------- |
| `hero`             | `title`, `text`, `picture`, `button_text`, `button_link`                                                   |
| `text`             | `body`, which is rich text                                                                                 |
| `picture`          | `picture`, `caption`                                                                                       |
| `picture_text`     | `picture`, `title`, `text`, which is rich text, and `side`, which is `left`, `right` or empty for the left |
| `gallery`          | `pictures`, which holds several, and `caption`                                                             |
| `quote`            | `text`, `name`, `about`                                                                                    |
| `question`         | `question`, and `answer`, which is rich text                                                               |
| `frontend.contact` | `title`, `text`                                                                                            |

`frontend.contact` is the website module's **Contact form** block. Its template is `views/blocks/frontend/contact.blade.php`, and it also gets `$form`, the form with its messages, to print with `{{ $form }}`. It shows only on the page chosen for the form, and only once. `$contact` is then empty, and on every other page the block is left out.

The module also adds **Entries from a list**. Its template is `views/blocks/frontend/newest.blade.php`, a folder deeper because of the dot in `frontend.newest`. It has the values `title`, `list` (the address of a list, such as `news`) and `count`, and it also gets `$entries`, the first published entries of that list in its order, which you use as the ones on a list page. An Entries from a list block inside one of those entries is left out of it, so two lists never draw each other without end. An unknown address or a list with nothing published gives none, and the plain template then prints nothing.

```blade
@foreach ($entries as $item)
    <a href="{{ $item->url }}">{{ $item->title }}</a>
@endforeach
```

### Blocks of your own

A theme can add kinds of block that fit its design. Each one is described in `theme.json` under `blocks` and drawn by a template in `views/blocks/`, and editors see it under **Add a block** while the site uses your theme. This is a `blocks` key with one block, a price table.

```json
"blocks": {
    "price_table": {
        "label": "Price table",
        "description": "Two prices beside each other.",
        "values": {
            "title": { "label": "Title", "type": "text", "required": true },
            "small": { "label": "Price of a small one", "type": "number" },
            "large": { "label": "Price of a large one", "type": "number", "settings": { "whole": true }, "help": "Without the currency." },
            "link": { "label": "Where to order", "type": "url", "settings": { "own_site": true } }
        }
    }
}
```

Its template is `views/blocks/price_table.blade.php`.

```blade
<h2>{{ $block->text('title') }}</h2>
<p>Small {{ $block->text('small') }}, large {{ $block->text('large') }}</p>
@if ($block->href('link') !== '')
    <a href="{{ $block->href('link') }}">Order</a>
@endif
```

A theme brings up to 20 blocks, each with 1 to 20 values. A name of a block or of a value is lowercase letters, digits and underscores, and a label has up to 60 characters. A value has one of the types `text`, `textarea`, `rich_text`, `url`, `number`, `select`, `checkbox` and `file`, with the settings a field of that type takes, such as `{"accept": ["image/*"]}` for a file. A dropdown takes `{"options": {"kind": "static", "options": [{"value": "left", "label": "Left"}]}}`. A block can't take the name of one of StarSystem's own, and a block with a mistake is left out while the rest of the theme works. The Website page says why under your theme.

The block is stored as `frontend.<folder>.price_table`, so the class around it is `block--frontend-<folder>-price_table`. When a site changes to another theme, blocks it already has are still drawn by your template, though nobody can add one. Keep the template to itself, since `theme::` then names the new theme and your stylesheet isn't loaded.

The default theme has its own templates for the hero, picture, picture with text, gallery, entries from a list and contact form in `views/blocks/`, so a copy of it carries them along. Its hero without a picture stands on the site's color, and its lists show the entry's `picture()` beside the title. Delete one of those files to get the plain template back.

A module can add kinds of block too. Your theme draws one of those, such as `notes.opening_hours`, with `views/blocks/notes/opening_hours.blade.php`.

## Styles, scripts and pictures

Files in `assets/` are the only ones a browser can fetch. These kinds are served: `css`, `js`, `mjs`, `map`, `json`, `png`, `jpg`, `jpeg`, `gif`, `webp`, `svg`, `ico`, `woff` and `woff2`.

Link them with `$theme->assetUrl()`. It adds the theme's version to the address, and browsers keep a file for an hour, so raise `version` in `theme.json` when you change one.

## When a theme is broken

A folder with a bad name, a `theme.json` with a mistake or a version requirement that isn't met is left out, and the Website page says why. A site that had chosen it shows the default theme.

A mistake inside a template is different. A missing template or a PHP error makes that page fail, with the reason in `storage/logs`. Open each kind of page after you change something.

A block is the exception. When drawing one fails, visitors get the rest of the page without it, and the preview in the admin names the block that could not be shown. The reason is in `storage/logs`. The Modules page shows it too when the template came with a module, or with a theme the site no longer uses.

## A complete small theme

Make these files in `themes/plain`, then choose **Plain** on the Website page.

`theme.json`

```json
{
    "name": "Plain",
    "version": "1.0.0",
    "requires": { "starsystem": "^0.1" }
}
```

`views/layout.blade.php`

```blade
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', $site['locale']) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    {{ $page['head'] }}
    <link rel="stylesheet" href="{{ $theme->assetUrl('style.css') }}">
</head>
<body>
    <nav>
        @foreach ($menu as $item)
            <a href="{{ $item['url'] }}"@if ($item['current']) aria-current="page"@endif>{{ $item['label'] }}</a>
        @endforeach
    </nav>
    <main>
        @yield('content')
    </main>
</body>
</html>
```

`views/home.blade.php`

```blade
@extends('theme::layout')

@section('content')
    <h1>{{ $entry ? $entry->title : $site['name'] }}</h1>
    @if ($entry)
        {!! $entry->html('body') !!}
    @endif
@endsection
```

`views/entry.blade.php`

```blade
@extends('theme::layout')

@section('content')
    @if (! $entry->leads())
        <h1>{{ $entry->title }}</h1>
    @endif
    @foreach ($entry->fields() as $field)
        @continue(! $entry->has($field['key']))
        @if (in_array($field['type'], ['rich_text', 'blocks'], true))
            {!! $entry->html($field['key'], $entry->leads()) !!}
        @else
            <p>{{ $field['label'] }}, {{ $entry->text($field['key']) }}</p>
        @endif
    @endforeach
@endsection
```

`views/list.blade.php`

```blade
@extends('theme::layout')

@section('content')
    <h1>{{ $route['label'] }}</h1>
    <ul>
        @foreach ($entries as $item)
            <li><a href="{{ $item->url }}">{{ $item->title }}</a> {{ $item->listedDate() }}</li>
        @endforeach
    </ul>
    @if ($next)
        <a href="{{ $next }}">More</a>
    @endif
@endsection
```

`views/404.blade.php`

```blade
@extends('theme::layout')

@section('content')
    <h1>Page not found</h1>
    <p><a href="{{ $site['url'] }}">Go to the home page</a></p>
@endsection
```

`assets/style.css`

```css
body {
    font-family: system-ui, sans-serif;
    max-width: 40rem;
    margin: 0 auto;
    padding: 1rem;
}

nav a {
    margin-right: 1rem;
}
```
