<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A module's field type is its slug, a dot and a name, up to 97 characters.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ss_fields', function (Blueprint $table) {
            $table->string('type', 100)->change();
        });
    }

    public function down(): void
    {
        Schema::table('ss_fields', function (Blueprint $table) {
            $table->string('type', 32)->change();
        });
    }
};
