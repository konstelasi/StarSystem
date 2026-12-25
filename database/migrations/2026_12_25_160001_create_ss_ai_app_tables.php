<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Which AI app a key was made for by signing in. The id is the https
        // address the app names itself with. All three are empty for a key
        // that was typed in by hand.
        Schema::table('ss_api_keys', function (Blueprint $table) {
            $table->string('ai_app_id', 2048)->nullable()->after('name');
            $table->string('ai_app_name', 100)->nullable()->after('ai_app_id');
            $table->dateTime('ai_app_connected_at')->nullable()->after('ai_app_name');
        });

        // The one-time codes a browser carries back to an app, which trades
        // one for the secret of a key. Only a hash is stored. The row holds
        // what the person chose, since the key is made at the trade.
        Schema::create('ss_ai_app_codes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('ss_sites')->cascadeOnDelete();
            $table->char('code_hash', 64)->unique();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->text('app_id');
            $table->string('app_name', 100);
            $table->text('redirect_uri');
            $table->text('resource');
            $table->char('challenge', 43);
            $table->json('permissions');
            $table->string('key_name', 100);
            $table->dateTime('key_expires_at');
            // The key to renew, when the app was connected before.
            $table->foreignId('renews_key_id')->nullable()->constrained('ss_api_keys')->cascadeOnDelete();
            $table->dateTime('expires_at')->index();
            $table->dateTime('used_at')->nullable();
            // What the trade made, so a second use of the code can stop it.
            $table->foreignId('secret_id')->nullable()->constrained('ss_api_key_secrets')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ss_ai_app_codes');

        Schema::table('ss_api_keys', function (Blueprint $table) {
            $table->dropColumn(['ai_app_id', 'ai_app_name', 'ai_app_connected_at']);
        });
    }
};
