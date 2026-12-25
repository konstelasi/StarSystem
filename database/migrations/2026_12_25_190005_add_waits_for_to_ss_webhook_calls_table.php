<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ss_webhook_calls', function (Blueprint $table) {
            // The model whose fields are still being rewritten, so the call
            // isn't made before anyone can build from them.
            $table->unsignedBigInteger('waits_for')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('ss_webhook_calls', function (Blueprint $table) {
            $table->dropColumn('waits_for');
        });
    }
};
