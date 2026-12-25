<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Addresses that showed something before, on this site or on the one
        // it replaced. A row leads to an entry, whatever its address is by
        // now, or to the address the owner wrote in `target`.
        Schema::create('ss_old_addresses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('ss_sites')->cascadeOnDelete();
            // Compared byte by byte, so "café" and "cafe" stay two addresses.
            $table->string('path', 191)->charset('utf8mb4')->collation('utf8mb4_bin');
            $table->foreignId('model_id')->nullable()->constrained('ss_models')->cascadeOnDelete();
            $table->unsignedBigInteger('entry_id')->nullable();
            $table->string('target', 500)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->unique(['tenant_id', 'path']);
            $table->index(['tenant_id', 'entry_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ss_old_addresses');
    }
};
