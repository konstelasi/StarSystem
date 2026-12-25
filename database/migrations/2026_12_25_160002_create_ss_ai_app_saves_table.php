<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row for each thing an AI app saved. It is what the key's page
        // lists, what the daily limit counts, and how a request that is sent
        // twice is noticed. It holds nothing of what was written.
        Schema::create('ss_ai_app_saves', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('ss_sites')->cascadeOnDelete();
            $table->foreignId('key_id')->constrained('ss_api_keys')->cascadeOnDelete();
            $table->string('tool', 40);
            // An entry has a model and a number, a file has neither.
            $table->unsignedBigInteger('model_id')->nullable();
            $table->unsignedBigInteger('entry_id')->nullable();
            $table->uuid('file_id')->nullable();
            $table->char('fingerprint', 64);
            $table->dateTime('created_at')->index();

            $table->index(['key_id', 'created_at']);
            $table->index(['key_id', 'fingerprint', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ss_ai_app_saves');
    }
};
