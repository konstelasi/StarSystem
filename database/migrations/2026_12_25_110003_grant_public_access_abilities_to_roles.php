<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * The built-in Administrator gets both. So does each role that could make
     * a model public from the Website page, so no role loses that.
     */
    public function up(): void
    {
        $administrators = DB::table('ss_roles')->whereNull('tenant_id')->where('name', 'Administrator')->pluck('id');

        foreach (['view', 'update'] as $action) {
            $roles = DB::table('ss_role_abilities')->where('ability', "site.{$action}")->pluck('role_id')->merge($administrators)->unique();

            foreach ($roles as $role) {
                DB::table('ss_role_abilities')->insertOrIgnore(['role_id' => $role, 'ability' => "public_access.{$action}"]);
            }
        }
    }

    public function down(): void
    {
        DB::table('ss_role_abilities')->whereIn('ability', ['public_access.view', 'public_access.update'])->delete();
    }
};
