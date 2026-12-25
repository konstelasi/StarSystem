<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const GRANTS = [
        'Administrator' => ['ai.use', 'ai.manage'],
        'Editor' => ['ai.use'],
    ];

    public function up(): void
    {
        foreach (self::GRANTS as $name => $abilities) {
            $role = DB::table('ss_roles')->whereNull('tenant_id')->where('name', $name)->value('id');

            if ($role === null) {
                continue;
            }

            foreach ($abilities as $ability) {
                DB::table('ss_role_abilities')->insertOrIgnore(['role_id' => $role, 'ability' => $ability]);
            }
        }
    }

    public function down(): void
    {
        DB::table('ss_role_abilities')->whereIn('ability', ['ai.use', 'ai.manage'])->delete();
    }
};
