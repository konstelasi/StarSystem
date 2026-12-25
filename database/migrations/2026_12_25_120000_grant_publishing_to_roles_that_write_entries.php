<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const WRITING = ['entries.create', 'entries.update', 'entries.update_own'];

    public function up(): void
    {
        // Publishing used to come with being able to write an entry. It is an
        // ability of its own now, so every role that writes gets it, for the
        // same models, and nobody loses anything.
        $everywhere = DB::table('ss_role_abilities')->whereIn('ability', self::WRITING)->distinct()->pluck('role_id');

        foreach ($everywhere as $role) {
            DB::table('ss_role_abilities')->insertOrIgnore(['role_id' => $role, 'ability' => 'entries.publish']);
        }

        $perModel = DB::table('ss_role_model_abilities')->whereIn('ability', self::WRITING)->distinct()->get(['role_id', 'model_id']);

        foreach ($perModel as $row) {
            DB::table('ss_role_model_abilities')->insertOrIgnore(['role_id' => $row->role_id, 'model_id' => $row->model_id, 'ability' => 'entries.publish']);
        }
    }

    public function down(): void
    {
        DB::table('ss_role_abilities')->where('ability', 'entries.publish')->delete();
        DB::table('ss_role_model_abilities')->where('ability', 'entries.publish')->delete();
    }
};
