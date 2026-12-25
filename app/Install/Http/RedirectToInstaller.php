<?php

namespace App\Install\Http;

use App\Install\Installation;
use App\Install\Subfolder;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sends every request to /install until StarSystem is installed, or says why
 * the installer can't be reached from where the files are.
 *
 * Without it, a fresh upload answers its first visitor with a
 * MissingAppKeyException from the cookie middleware. This runs globally,
 * before the web group, so no session or cookie code is touched first.
 */
class RedirectToInstaller
{
    private readonly string $root;

    public function __construct(private readonly Installation $installation, ?string $root = null)
    {
        $this->root = $root ?? base_path();
    }

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->installation->installed()) {
            return $next($request);
        }

        if (($folder = Subfolder::of($request)) !== null) {
            return $this->misplaced($folder);
        }

        // The domain opens the folder itself and the address names public/.
        // The installer's cookie belongs to /install, so it starts there.
        if ($request->getBasePath() === '/public') {
            return new RedirectResponse($request->getSchemeAndHttpHost().'/install');
        }

        // File managers hide names that start with a dot, so it is easily
        // left behind. Without it anyone could read .env and storage.
        if ($request->server('SCRIPT_NAME') === '/index.php' && ! is_file($this->root.'/.htaccess')) {
            return PlainPage::answer('A hidden file is missing', [
                'The file ".htaccess" from the StarSystem zip isn\'t here. It keeps your settings and stored files private, and StarSystem\'s addresses don\'t work without it.',
                'In your file manager, turn on "Show hidden files", then copy ".htaccess" next to the file "index.php".',
            ], 'Then reload this page.');
        }

        if ($request->is('install', 'install/*')) {
            return $next($request);
        }

        return new RedirectResponse(url('/install'));
    }

    private function misplaced(string $folder): Response
    {
        // Some hosts preview an account at an address such as /~name/.
        if (str_starts_with($folder, '~')) {
            return PlainPage::answer('Open StarSystem at its own domain', [
                'This is your host\'s preview address, and StarSystem can\'t be installed through it.',
            ], 'Open your own domain instead.');
        }

        return PlainPage::answer('StarSystem is one folder too deep', [
            "Its files are in the folder \"{$folder}\", so it can't run at this address.",
            'Move everything inside that folder up into the folder your domain opens, often called public_html. Include the hidden file .htaccess.',
            "Or, in your hosting panel, point the domain at the folder \"{$folder}/public\".",
        ], "Then open your domain without \"/{$folder}\" at the end.");
    }
}
