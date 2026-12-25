<?php

use App\Modules\ModuleException;
use App\Modules\ModuleManager;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * The public pages were part of StarSystem and are a module now, so an
     * install that had them gets the module switched on. The row is written
     * directly, which runs no module code and so works in safe mode too.
     * A row that exists is someone's own choice and stays.
     */
    public function up(): void
    {
        // Read with a default, since an update can run with a config cached
        // before the key existed.
        if (! config('modules.enable_bundled', true)) {
            return;
        }

        try {
            $module = app(ModuleManager::class)->find('frontend');
        } catch (ModuleException) {
            return;
        }

        DB::table('ss_modules')->insertOrIgnore([
            'slug' => $module->slug,
            'name' => $module->name,
            'version' => $module->version,
            'enabled' => true,
            'installed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * The module stays as it is. What this switched on can't be told apart
     * from what the owner chose since.
     */
    public function down(): void {}
};
