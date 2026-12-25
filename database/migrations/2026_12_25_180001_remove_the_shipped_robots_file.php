<?php

use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * StarSystem used to ship public/robots.txt. The web server answers with
     * that file, so the one a site makes for itself would never be seen. A
     * file the owner changed is theirs, and stays.
     */
    public function up(): void
    {
        $file = public_path('robots.txt');

        if (is_file($file) && preg_split('/\R/', trim((string) file_get_contents($file))) === ['User-agent: *', 'Disallow:']) {
            // A host that forbids it keeps a file that allows everything.
            @unlink($file);
        }
    }

    public function down(): void {}
};
