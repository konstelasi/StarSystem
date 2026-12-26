<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One tool of a module that a person allowed one key. `mark` is the
        // fingerprint of the tool as it was then, so a tool an update changed
        // no longer matches. The title and ability are kept to name the tool,
        // and to ask for the ability, while its module is off.
        Schema::create('ss_api_key_tools', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('ss_sites')->cascadeOnDelete();
            $table->foreignId('key_id')->constrained('ss_api_keys')->cascadeOnDelete();
            $table->string('module', 64)->index();
            $table->string('tool', 40);
            $table->string('title', 60);
            $table->string('ability', 100);
            $table->char('mark', 64);
            $table->dateTime('created_at');

            $table->unique(['key_id', 'tool']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ss_api_key_tools');
    }
};
