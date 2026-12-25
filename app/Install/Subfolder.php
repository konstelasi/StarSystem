<?php

namespace App\Install;

use Illuminate\Http\Request;

/**
 * The folder below the web root that StarSystem was unpacked into. It runs
 * only at the top of a domain, so before an install the owner is told how to
 * get it there.
 */
final class Subfolder
{
    /**
     * Such as "starsystem", or null when the domain opens StarSystem itself
     * or its public folder.
     */
    public static function of(Request $request): ?string
    {
        $script = str_replace('\\', '/', $request->server->getString('SCRIPT_NAME'));
        $folder = (string) preg_replace(['~/index\.php$~', '~/public$~'], '', $script);
        $folder = trim($folder, '/');

        return $folder === '' || $folder === 'index.php' || $folder === 'public' ? null : $folder;
    }
}
