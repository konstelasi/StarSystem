<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The provider a site's owner connected. No row means AI help is off.
        Schema::create('ss_ai_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->unique()->constrained('ss_sites')->cascadeOnDelete();
            $table->string('provider', 32);
            $table->string('address', 255)->nullable();
            $table->text('api_key')->nullable();
            $table->string('model', 128);
            $table->unsignedInteger('monthly_limit');
            $table->timestamps();
        });

        // Only counts, never what was asked or answered. It outlives the
        // connection, so reconnecting doesn't start the month again.
        Schema::create('ss_ai_usage', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('ss_sites')->cascadeOnDelete();
            $table->char('month', 7);
            $table->unsignedInteger('requests')->default(0);
            $table->unsignedBigInteger('input_tokens')->default(0);
            $table->unsignedBigInteger('output_tokens')->default(0);

            $table->unique(['tenant_id', 'month']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ss_ai_usage');
        Schema::dropIfExists('ss_ai_connections');
    }
};
