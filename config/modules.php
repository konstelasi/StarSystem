<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Modules folder
    |--------------------------------------------------------------------------
    |
    | Each module lives in its own folder here, named after the module, with
    | a module.json manifest at its top. Modules are uploaded as zips from
    | the admin, or copied in over FTP, so they never need Composer.
    |
    */

    'path' => env('STARSYSTEM_MODULES_PATH', base_path('modules')),

    /*
    |--------------------------------------------------------------------------
    | Bundled modules
    |--------------------------------------------------------------------------
    |
    | Modules that ship with StarSystem are switched on as it installs. An
    | install that should stay headless sets STARSYSTEM_ENABLE_BUNDLED=false
    | before installing. A switch the owner makes later is kept either way.
    |
    */

    'enable_bundled' => (bool) env('STARSYSTEM_ENABLE_BUNDLED', true),

    /*
    |--------------------------------------------------------------------------
    | StarSystem version
    |--------------------------------------------------------------------------
    |
    | What each module's and theme's `requires.starsystem` constraint is
    | checked against. It comes from the VERSION file, which every release
    | sets, and a pre-release counts as the version it leads to.
    |
    */

    'core_version' => preg_replace('/-.*$/', '', trim((string) @file_get_contents(base_path('VERSION')))) ?: '0.0.0',

    /*
    |--------------------------------------------------------------------------
    | Safe mode
    |--------------------------------------------------------------------------
    |
    | A module whose provider throws is switched off on its own. If a module
    | breaks the site in a way that can't be caught, turn on safe mode and
    | only the modules that ship with StarSystem load: set
    | STARSYSTEM_SAFE_MODE=true, or, without a shell, upload an empty file
    | named `safe-mode` into the storage folder. The value `all`, in the
    | variable or as the text in the file, stops the shipped ones too. Then
    | disable the module under Modules in the admin (App\Modules\SafeMode
    | lists other ways) and delete the file again.
    |
    */

    'safe_mode' => env('STARSYSTEM_SAFE_MODE', false),

    'safe_mode_file' => storage_path('safe-mode'),

    /*
    |--------------------------------------------------------------------------
    | Zip uploads
    |--------------------------------------------------------------------------
    |
    | Limits for modules uploaded as zips in the admin. The upload is also
    | capped by PHP's upload_max_filesize and post_max_size.
    |
    */

    'upload_max_kb' => 20 * 1024,

    'max_files' => 5000,

    'max_unpacked_mb' => 100,

];
