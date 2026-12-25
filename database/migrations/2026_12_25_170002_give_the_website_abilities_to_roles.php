<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * The Website page asks for abilities of the website module now, so each role
     * that could open or change it keeps doing so.
     */
    public function up(): void
    {
        foreach (['view', 'update'] as $action) {
            foreach (DB::table('ss_role_abilities')->where('ability', "site.{$action}")->pluck('role_id') as $role) {
                DB::table('ss_role_abilities')->insertOrIgnore(['role_id' => $role, 'ability' => "frontend.{$action}"]);
            }
        }
    }

    public function down(): void
    {
        DB::table('ss_role_abilities')->whereIn('ability', ['frontend.view', 'frontend.update'])->delete();
    }
};
