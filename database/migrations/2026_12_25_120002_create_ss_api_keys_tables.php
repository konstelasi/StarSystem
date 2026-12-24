<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A key an outside program uses on one site: the account it acts as
        // and the role row that holds its permissions. A revoked key stays,
        // so entries and the activity log can still name it.
        Schema::create('ss_api_keys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('ss_sites')->cascadeOnDelete();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->foreignId('role_id')->unique()->constrained('ss_roles')->cascadeOnDelete();
            $table->string('name', 100);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('expires_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });

        // The secrets a key answers to. There is one, or two for a while after
        // it is rotated. Only a hash is stored, and the public id, which is
        // part of what the program sends, finds the row. `issued_to` is the
        // person who was shown the secret.
        Schema::create('ss_api_key_secrets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('api_key_id')->constrained('ss_api_keys')->cascadeOnDelete();
            // Letters of either case, so compared byte by byte.
            $table->char('public_id', 12)->charset('ascii')->collation('ascii_bin')->unique();
            $table->char('hash', 64);
            $table->char('last_four', 4);
            $table->foreignId('issued_to')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ss_api_key_secrets');
        Schema::dropIfExists('ss_api_keys');
    }
};
