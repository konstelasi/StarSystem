<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What the install owner changes on screen for the whole install. A
        // name with no row keeps what the config files say.
        Schema::create('ss_install_settings', function (Blueprint $table) {
            $table->string('name', 64)->primary();
            $table->string('value');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ss_install_settings');
    }
};
