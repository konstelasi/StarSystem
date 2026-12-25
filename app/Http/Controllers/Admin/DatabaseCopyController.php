<?php

namespace App\Http\Controllers\Admin;

use App\Activity\ActivityAction;
use App\Activity\InstallLog;
use App\Backup\DatabaseCopy;
use App\Backup\LastCopy;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Update\Updater;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Sends the whole database to the install owner's browser as one file,
 * compressed piece by piece. Nothing is written to the server's disk, so no
 * copy is left there for someone else to find.
 */
class DatabaseCopyController extends Controller
{
    public function __construct(
        private readonly DatabaseCopy $copy,
        private readonly Updater $updater,
        private readonly InstallLog $log,
        private readonly LastCopy $last,
    ) {}

    public function __invoke(Request $request): Response|RedirectResponse|StreamedResponse
    {
        // Typing the password again leads back here from a script's request,
        // which can't save a file. The page has the button to press.
        if ($request->hasHeader('X-Inertia')) {
            return to_route('admin.updates');
        }

        // Asking only about the file must not start one.
        if ($request->isMethod('HEAD')) {
            return response()->noContent();
        }

        if ($this->updater->running()) {
            return to_route('admin.updates')->withErrors(['copy' => 'An update is running. Try again when it is done.']);
        }

        $lock = Cache::lock('database-copy', LastCopy::SILENT_SECONDS);

        if (! $lock->get()) {
            return to_route('admin.updates')->withErrors(['copy' => 'A copy is being made already.']);
        }

        $this->last->started();
        $owner = $request->user();

        $name = preg_replace('/[^A-Za-z0-9.-]/', '-', $request->getHost()).'-'.now()->format('Y-m-d-Hi').'.sql.gz';

        return response()->streamDownload(function () use ($lock, $owner): void {
            try {
                $this->send($owner);
            } finally {
                $lock->release();
            }
        }, $name, [
            'Content-Type' => 'application/gzip',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    /**
     * A copy that fails halfway ends in a line that no import accepts and is
     * left without the end of its compression. Some tools read such a file
     * without a word, so neither alone is enough.
     */
    private function send(User $owner): void
    {
        if (function_exists('set_time_limit')) {
            set_time_limit(0);
        }

        // Carry on after the browser leaves, long enough to notice and stop,
        // or the next copy would be refused until the lock runs out.
        if (function_exists('ignore_user_abort')) {
            ignore_user_abort(true);
        }

        // A web server's buffers would hold the file in memory, and anything
        // already in them would spoil it. The console has only its caller's.
        if (PHP_SAPI !== 'cli') {
            while (ob_get_level() > 0 && ob_end_clean()) {
                // One buffer at a time.
            }
        }

        $gzip = null;

        try {
            $gzip = deflate_init(ZLIB_ENCODING_GZIP) ?: throw new RuntimeException('Compressing is not available.');

            $this->copy->write(function (string $piece) use ($gzip): void {
                $this->emit(deflate_add($gzip, $piece, ZLIB_SYNC_FLUSH));
                rescue(fn () => $this->last->stillGoing());
            });

            $this->emit(deflate_add($gzip, '', ZLIB_FINISH));
        } catch (Throwable $e) {
            if (! connection_aborted()) {
                report($e);

                if ($gzip !== null) {
                    echo deflate_add($gzip, "\nTHIS_COPY_IS_NOT_COMPLETE;\n", ZLIB_SYNC_FLUSH);
                    flush();
                }
            }

            // The database may be what failed, and the cache lives in it.
            rescue(fn () => $this->last->failed());

            return;
        }

        // Nothing here may throw, or an error page would follow a good file.
        rescue(fn () => $this->last->finished());
        $this->log->record(ActivityAction::INSTALL_DATABASE_COPIED, actor: $owner);
    }

    private function emit(string|false $compressed): void
    {
        echo $compressed;
        flush();

        if (connection_aborted()) {
            throw new RuntimeException('The download was stopped.');
        }
    }
}
