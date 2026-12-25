<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Set when the install owner turns an account's two-factor off, until
        // the person closes the notice that says so.
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('two_factor_removed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('two_factor_removed_at');
        });
    }
};
