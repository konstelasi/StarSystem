<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Which entries hold which file, since reading every entry to find
        // out would take too long. The site is the file's.
        Schema::create('ss_file_uses', function (Blueprint $table) {
            $table->foreignId('file_id')->constrained('ss_files')->cascadeOnDelete();
            $table->foreignId('model_id')->constrained('ss_models')->cascadeOnDelete();
            $table->unsignedBigInteger('entry_id');

            $table->primary(['file_id', 'model_id', 'entry_id']);
            $table->index(['model_id', 'entry_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ss_file_uses');
    }
};
