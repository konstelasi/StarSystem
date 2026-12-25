<?php

use App\Update\FileSwap;

/*
 * Finishes or undoes a file swap that was cut off. public/index.php reaches
 * this through storage/framework/maintenance.php before Composer's
 * autoloader, so nothing from vendor/ or the framework can be used here. It
 * runs from the copy SwapJournal made in the work folder's guard/.
 *
 * It also undoes a swap whose new version can't start. After a swap a
 * `trial` mark waits for the new version to answer a request. Each of the
 * update page's tries that finds it still there is counted, and after three
 * the old files go back. Visitors' requests don't count, so they can't
 * cause an undo.
 */

(static function (): void {
    $work = dirname(__DIR__);
    $journalPath = $work.'/swap.json';
    $trial = $work.'/trial';
    $isStep = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
        && str_ends_with(rtrim((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH), '/'), '/admin/updates/step');

    if (! is_file($journalPath) && ! ($isStep && is_file($trial))) {
        return;
    }

    $write = static function (string $path, array $data): void {
        file_put_contents($path.'.tmp', json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        rename($path.'.tmp', $path);
    };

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
        // A step running on trial is left to run.
        if (! is_file($journalPath)) {
            return;
        }

        $answer($updating);
    }

    clearstatcache();

    if (! is_file($journalPath)) {
        if (! $isStep || ! is_file($trial)) {
            flock($lock, LOCK_UN);

            return;
        }

        $tries = (int) file_get_contents($trial);

        if ($tries < 3) {
            file_put_contents($trial, (string) ($tries + 1));
            flock($lock, LOCK_UN);

            return;
        }

        $state = json_decode((string) @file_get_contents($work.'/state.json'), true);

        if (! is_array($state) || ! isset($state['units'], $state['added'], $state['to']['version'])) {
            @unlink($trial);
            flock($lock, LOCK_UN);

            return;
        }

        // The old version's updater carries the rollback on from here.
        $state['status'] = 'running';
        $state['mode'] = 'rollback';
        $state['step'] = 'restore';
        $state['failed_step'] = 'swap';
        $state['error'] = "Version {$state['to']['version']} couldn't start on this server.";
        $write($work.'/state.json', $state);
        $write($journalPath, [
            'to' => 'old',
            'root' => (string) file_get_contents(__DIR__.'/root'),
            'units' => $state['units'],
            'added' => $state['added'],
        ]);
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

    // A finished swap goes on trial, and an undone one is over.
    if ($journal['to'] === 'new') {
        file_put_contents($trial, '0');
    } else {
        @unlink($trial);
    }

    @unlink($journalPath);
    @unlink($work.'/swap-error.txt');

    if (function_exists('opcache_reset')) {
        @opcache_reset();
    }

    flock($lock, LOCK_UN);
    $answer($updating);
})();
