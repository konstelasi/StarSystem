<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What an entry held before each save that changed it. The entry as
        // it stands is in StarDust and has no row here. `fields` maps a
        // field's id to its label, type and value at the time, and
        // `changed_fields` maps the ids the next save changed to their labels.
        Schema::create('ss_entry_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('ss_sites')->cascadeOnDelete();
            $table->foreignId('model_id')->constrained('ss_models')->cascadeOnDelete();
            $table->unsignedBigInteger('entry_id');
            $table->unsignedInteger('version');
            $table->json('fields');
            $table->json('changed_fields');
            // The account or the API key that saved it. No foreign key, so a
            // version still says that somebody made it once they are gone.
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('key_id')->nullable();
            $table->timestamp('saved_at')->nullable();
            $table->timestamp('replaced_at')->useCurrent();

            $table->unique(['tenant_id', 'entry_id', 'version']);
            $table->index(['tenant_id', 'replaced_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ss_entry_versions');
    }
};
