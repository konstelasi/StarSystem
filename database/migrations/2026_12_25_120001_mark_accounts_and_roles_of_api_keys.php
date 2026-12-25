<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // An API key acts as an account, so what it writes has an author, and
        // its permissions are kept like a role's. Neither is a person's, and
        // these marks keep them out of sign-in and off the Roles page.
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_api_key')->default(false)->after('is_install_owner');
        });

        Schema::table('ss_roles', function (Blueprint $table) {
            $table->boolean('is_api_key')->default(false)->after('system');
        });
    }

    public function down(): void
    {
        // Without the marks these would turn into ordinary accounts and roles.
        DB::table('ss_roles')->where('is_api_key', true)->delete();
        DB::table('users')->where('is_api_key', true)->delete();

        Schema::table('ss_roles', function (Blueprint $table) {
            $table->dropColumn('is_api_key');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('is_api_key');
        });
    }
};
