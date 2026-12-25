<?php

use App\Update\FileSwap;

/*
 * Finishes or undoes a file swap that was cut off. public/index.php reaches
 * this through storage/framework/maintenance.php before Composer's
 * autoloader, so nothing from vendor/ or the framework can be used here. It
 * runs from the copy SwapJournal made in the work folder's guard/.
 */

(static function (): void {
    $work = dirname(__DIR__);
    $journalPath = $work.'/swap.json';

    if (! is_file($journalPath)) {
        return;
    }

    // Never goes on to boot: the classes loaded here may differ from the
    // ones of the version that is now in place.
    $answer = static function (string $message): never {
        http_response_code(503);
        header('Retry-After: 5');
        header('Refresh: 5');

        if (str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'json')) {
            header('Content-Type: application/json');
            echo json_encode(['message' => $message]);
        } else {
            header('Content-Type: text/html; charset=utf-8');
            echo '<!DOCTYPE html><html lang="en"><meta charset="utf-8"><title>Updating</title><p>'.htmlspecialchars($message).'</p>';
        }

        exit;
    };
    $updating = 'This site is being updated. The page reloads by itself in a moment.';

    $lock = @fopen($work.'/lock', 'c');

    // The updater holds this while it swaps.
    if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
        $answer($updating);
    }

    clearstatcache();

    if (! is_file($journalPath)) {
        flock($lock, LOCK_UN);

        return;
    }

    $journal = json_decode((string) file_get_contents($journalPath), true);

    if (! is_array($journal) || ! isset($journal['to'], $journal['root'], $journal['units'], $journal['added'])) {
        @unlink($journalPath);
        flock($lock, LOCK_UN);

        return;
    }

    ignore_user_abort(true);

    if (function_exists('set_time_limit')) {
        @set_time_limit(120);
    }

    require_once __DIR__.'/Files.php';
    require_once __DIR__.'/UpdateException.php';
    require_once __DIR__.'/FileSwap.php';

    // The same folders the updater unpacks into and backs up into.
    $swap = new FileSwap($journal['root'], $work.'/staging/starsystem', $work.'/backup');

    try {
        if ($journal['to'] === 'new') {
            try {
                $swap->apply($journal['units']);
            } catch (Throwable) {
                $journal['to'] = 'old';
                file_put_contents($journalPath.'.tmp', json_encode($journal, JSON_UNESCAPED_SLASHES));
                rename($journalPath.'.tmp', $journalPath);
                $swap->restore($journal['units'], $journal['added']);
            }
        } else {
            $swap->restore($journal['units'], $journal['added']);
        }
    } catch (Throwable $e) {
        // The journal stays, so each later request tries again.
        @file_put_contents($work.'/swap-error.txt', $e->getMessage()."\n");
        flock($lock, LOCK_UN);
        $answer('StarSystem couldn\'t put its files back in place. If this is your site, check with your host that its folder can be written to, then reload this page. The reason is in storage/app/update/swap-error.txt.');
    }

    @unlink($journalPath);
    @unlink($work.'/swap-error.txt');

    if (function_exists('opcache_reset')) {
        @opcache_reset();
    }

    flock($lock, LOCK_UN);
    $answer($updating);
})();
