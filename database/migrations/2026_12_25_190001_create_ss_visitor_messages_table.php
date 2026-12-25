<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What visitors send through the website's contact form. It is here and
        // not among the entries, so no setting of a model can publish it and no
        // key can read it. The visitor's network address is not kept.
        Schema::create('ss_visitor_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('ss_sites')->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('email', 190);
            $table->string('phone', 40)->nullable();
            $table->text('message');
            // The address of the page the form was on.
            $table->string('page', 120);
            $table->boolean('suspicious')->default(false);
            $table->boolean('mail_failed')->default(false);
            $table->timestamp('read_at')->nullable();
            $table->timestamp('created_at')->useCurrent()->index();

            $table->index(['tenant_id', 'id']);
            $table->index(['tenant_id', 'read_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ss_visitor_messages');
    }
};
