<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Moments are stored in UTC. This is the zone they are shown in
        // where no person's own zone is known, such as on the website.
        Schema::table('ss_sites', function (Blueprint $table) {
            $table->string('timezone', 64)->default('UTC')->after('locale');
        });
    }

    public function down(): void
    {
        Schema::table('ss_sites', function (Blueprint $table) {
            $table->dropColumn('timezone');
        });
    }
};
