<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A create or an upload an app marked so it can be sent again safely.
        // The mark and the request are kept as hashes, and the first answer
        // whole. Without a status the work isn't finished.
        Schema::create('ss_api_repeats', function (Blueprint $table) {
            $table->id();
            $table->foreignId('api_key_id')->constrained('ss_api_keys')->cascadeOnDelete();
            $table->char('mark', 64);
            $table->char('request', 64);
            $table->char('claim', 16);
            $table->dateTime('claimed_at')->index();
            $table->unsignedSmallInteger('status')->nullable();
            $table->mediumText('answer')->nullable();
            $table->string('location', 2048)->nullable();
            $table->unique(['api_key_id', 'mark']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ss_api_repeats');
    }
};
