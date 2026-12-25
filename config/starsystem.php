<?php

use App\Update\FeedSignature;

return [

    /*
    |--------------------------------------------------------------------------
    | Multi-site
    |--------------------------------------------------------------------------
    |
    | StarSystem launches with one site but is built for many. While this is
    | false, every request resolves to the default site whatever its Host.
    | Once true, only hosts listed in a site's domains are accepted, and any
    | other Host gets a 404, so a forged Host header can't reach a site.
    |
    */

    'multisite' => (bool) env('STARSYSTEM_MULTISITE', false),

    'default_site' => 1,

    /*
    |--------------------------------------------------------------------------
    | Entries
    |--------------------------------------------------------------------------
    |
    | Deleting an entry moves it to its model's trash. A daily job deletes
    | entries that have been in the trash longer than this many days for
    | good, the same as the media library does with its files.
    |
    */

    'entries' => [
        'trash_days' => (int) env('STARSYSTEM_ENTRY_TRASH_DAYS', 30),

        // How long the versions of an entry are kept after a later save
        // replaced them, and how many of one entry. A site can choose its
        // own numbers, and 0 days means they are never too old.
        'version_days' => 90,
        'version_count' => 100,
    ],

    /*
    |--------------------------------------------------------------------------
    | Themes
    |--------------------------------------------------------------------------
    |
    | A theme is a folder of templates, styles and a theme.json, and decides
    | how a site's public pages look. Each lives in its own folder here, and
    | a site shows the one it chose, else the default theme named below.
    | Themes are PHP, so they are copied in over FTP and never installed
    | from a request.
    |
    */

    'themes' => [
        'path' => env('STARSYSTEM_THEMES_PATH', base_path('themes')),
        'default' => 'default',
    ],

    /*
    |--------------------------------------------------------------------------
    | Content API
    |--------------------------------------------------------------------------
    |
    | How many requests a minute one network address may send without a key,
    | and one key may send. Answers without a key may be kept by browsers and
    | caches for this many seconds, so an entry that was just unpublished can
    | be seen that much longer. 0 means they ask every time.
    |
    */

    'api' => [
        'requests_without_key' => (int) env('STARSYSTEM_API_REQUESTS_WITHOUT_KEY', 120),
        'requests_with_key' => (int) env('STARSYSTEM_API_REQUESTS_WITH_KEY', 300),
        'cache_seconds' => (int) env('STARSYSTEM_API_CACHE_SECONDS', 60),
    ],

    /*
    |--------------------------------------------------------------------------
    | AI apps
    |--------------------------------------------------------------------------
    |
    | How often one connected AI app may save something, in a minute and in 24
    | hours. An app that lost its way then stops before it has touched every
    | entry of a site.
    |
    */

    'ai_apps' => [
        'saves_per_minute' => (int) env('STARSYSTEM_AI_APPS_SAVES_PER_MINUTE', 30),
        'saves_per_day' => (int) env('STARSYSTEM_AI_APPS_SAVES_PER_DAY', 500),
    ],

    /*
    |--------------------------------------------------------------------------
    | Activity log
    |--------------------------------------------------------------------------
    |
    | A daily job deletes log rows older than this many days. Set it to 0 to
    | keep them for good. A row names the person who did something, so a
    | shorter time keeps less about people who have since left.
    |
    */

    'activity' => [
        'keep_days' => (int) env('STARSYSTEM_ACTIVITY_KEEP_DAYS', 365),
    ],

    /*
    |--------------------------------------------------------------------------
    | AI help
    |--------------------------------------------------------------------------
    |
    | AI help is off until a site's owner connects a provider in the admin.
    | A request gives up after this many seconds. Many shared hosts stop a
    | request at 30, and giving up first leaves time to say what happened.
    |
    | A provider address on a private or local network is refused, so nobody
    | can use this server to reach machines behind its firewall. Turn the
    | second setting on to use a model that runs on such a machine, such as
    | one at http://localhost:11434/v1.
    |
    */

    'ai' => [
        'timeout' => (int) env('STARSYSTEM_AI_TIMEOUT', 20),
        'allow_private_addresses' => (bool) env('STARSYSTEM_AI_ALLOW_PRIVATE_ADDRESSES', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Updates
    |--------------------------------------------------------------------------
    |
    | Where this install looks for new versions: the release.json published
    | with every release. GitHub's "latest" address always serves the newest
    | one. Set it to an empty value to turn update checks off.
    |
    | A feed is only believed when it is signed with the release key. The
    | public key is built in. A copy of StarSystem that publishes its own
    | releases changes the built-in key, and an install that follows another
    | feed sets STARSYSTEM_UPDATE_KEY. An empty key refuses every feed.
    |
    */

    'updates' => [
        'feed' => env('STARSYSTEM_UPDATE_FEED', 'https://github.com/konstelasi/StarSystem/releases/latest/download/release.json'),
        'public_key' => env('STARSYSTEM_UPDATE_KEY', FeedSignature::PUBLIC_KEY),
    ],

];
