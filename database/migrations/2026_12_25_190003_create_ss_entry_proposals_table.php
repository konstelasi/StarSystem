<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Changes to an entry that wait for a person. `changes` maps a
        // field's id to its label, the value it had when the change was
        // suggested and the value it would get.
        Schema::create('ss_entry_proposals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('ss_sites')->cascadeOnDelete();
            $table->foreignId('model_id')->constrained('ss_models')->cascadeOnDelete();
            $table->unsignedBigInteger('entry_id');
            $table->foreignId('key_id')->constrained('ss_api_keys')->cascadeOnDelete();
            $table->json('changes');
            $table->string('reason', 300)->nullable();
            $table->string('status', 16);
            // No foreign key, so a decision stays one once the account is gone.
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['tenant_id', 'status', 'model_id', 'entry_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ss_entry_proposals');
    }
};
