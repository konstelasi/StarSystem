<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per run over one WordPress export file.
        Schema::create('ss_wp_imports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('ss_sites');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 16);
            $table->string('file_name', 255);
            $table->string('path', 500)->nullable();
            $table->boolean('uploaded')->default(false);
            $table->string('source', 191)->default('');
            // How many elements of the file have been read.
            $table->unsignedInteger('scanned')->default(0);
            $table->json('summary')->nullable();
            $table->json('options')->nullable();
            $table->text('error')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'id']);
            $table->index(['status', 'updated_at']);
        });

        // The posts and files read out of the export, so the XML is read once.
        Schema::create('ss_wp_import_rows', function (Blueprint $table) {
            $table->id();
            $table->foreignId('import_id')->constrained('ss_wp_imports')->cascadeOnDelete();
            $table->unsignedInteger('position');
            $table->string('kind', 8);
            $table->string('post_type', 64);
            $table->unsignedBigInteger('wp_id');
            $table->longText('payload');
            $table->string('state', 8)->default('waiting');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->json('notes')->nullable();

            $table->unique(['import_id', 'position']);
            $table->index(['import_id', 'state', 'kind', 'position']);
        });

        // What each WordPress id became on a site. It outlives the import, so
        // a later import of the same WordPress site doesn't make doubles.
        Schema::create('ss_wp_import_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('ss_sites');
            $table->unsignedBigInteger('import_id')->nullable();
            $table->string('source', 191);
            $table->string('kind', 8);
            $table->unsignedBigInteger('wp_id');
            $table->unsignedBigInteger('model_id')->nullable();
            $table->unsignedBigInteger('entry_id')->nullable();
            $table->unsignedBigInteger('file_id')->nullable();
            $table->string('slug', 191)->nullable();
            $table->char('url_hash', 64)->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'source', 'kind', 'wp_id']);
            $table->index(['tenant_id', 'source', 'url_hash']);
            $table->index(['tenant_id', 'model_id', 'slug']);
            $table->index(['import_id', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ss_wp_import_links');
        Schema::dropIfExists('ss_wp_import_rows');
        Schema::dropIfExists('ss_wp_imports');
    }
};
