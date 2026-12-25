<?php

use App\Modules\ModuleManager;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Switches on the modules that ship with StarSystem, once. An owner who
     * switches one off later keeps it off, since this never runs again.
     */
    public function up(): void
    {
        app(ModuleManager::class)->enableBundled();
    }

    /**
     * A module that was switched on stays on. Which ones this switched on
     * can't be told apart from what the owner chose since.
     */
    public function down(): void {}
};
