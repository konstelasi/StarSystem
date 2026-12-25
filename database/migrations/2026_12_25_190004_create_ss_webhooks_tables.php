<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ss_webhooks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('ss_sites')->cascadeOnDelete();
            $table->string('name', 100);
            // Both encrypted. The address of a build hook is a secret by itself.
            $table->text('url');
            $table->string('host', 190);
            $table->text('secret');
            $table->boolean('active')->default(true);
            $table->timestamp('last_called_at')->nullable();
            $table->unsignedSmallInteger('last_status')->nullable();
            $table->string('last_error', 190)->nullable();
            $table->boolean('given_up')->default(false);
            $table->timestamps();
        });

        Schema::create('ss_webhook_calls', function (Blueprint $table) {
            $table->id();
            $table->foreignId('webhook_id')->constrained('ss_webhooks')->cascadeOnDelete();
            // Not "changes", which every Eloquent model already has as a property.
            $table->json('changed');
            $table->boolean('more')->default(false);
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->dateTime('next_at')->index();
            // Set while the call is on its way, so new changes don't join it.
            $table->dateTime('sending_until')->nullable();
            $table->dateTime('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ss_webhook_calls');
        Schema::dropIfExists('ss_webhooks');
    }
};
