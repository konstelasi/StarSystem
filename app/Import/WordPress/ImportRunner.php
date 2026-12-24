<?php

namespace App\Import\WordPress;

use App\Activity\ActivityAction;
use App\Activity\ActivityLog;
use App\Models\User;
use App\Models\WordPressImport;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File as Filesystem;

/**
 * Does one request's worth of whatever an import is waiting for: reading,
 * importing or undoing. The page asks again until nothing is left, and the
 * schedule does the same for an import nobody is watching.
 */
final class ImportRunner
{
    /** Work stops being started after this long, well inside a host's 30 second limit. */
    public const SECONDS = 8;

    public function __construct(
        private readonly Scanner $scanner,
        private readonly Importer $importer,
        private readonly ActivityLog $activity,
    ) {}

    /**
     * False when another request is already working on this import.
     */
    public function step(WordPressImport $import, float $seconds = self::SECONDS): bool
    {
        $lock = Cache::lock("wp-import:{$import->id}", 60);

        if (! $lock->get()) {
            return false;
        }

        try {
            @set_time_limit(60);
            $import->refresh();
            $until = microtime(true) + $seconds;

            match ($import->status) {
                WordPressImport::SCANNING => $this->scan($import, $until),
                WordPressImport::IMPORTING => $this->work($import, $until, $this->importer->next(...), WordPressImport::DONE, ActivityAction::IMPORT_FINISHED),
                WordPressImport::UNDOING => $this->work($import, $until, $this->importer->undoNext(...), WordPressImport::UNDONE, ActivityAction::IMPORT_UNDONE),
                default => null,
            };
        } finally {
            $lock->release();
        }

        return true;
    }

    private function scan(WordPressImport $import, float $until): void
    {
        try {
            $this->scanner->scan($import, $until);
        } catch (WxrException $e) {
            $import->status = WordPressImport::FAILED;
            $import->error = $e->getMessage();
            $import->save();

            return;
        }

        // The export holds drafts and email addresses, so an uploaded copy
        // goes once it has been read. A file the person placed stays.
        if ($import->status === WordPressImport::READY && $import->uploaded && $import->path !== null) {
            Filesystem::delete($import->path);
            $import->path = null;
            $import->save();
        }
    }

    /**
     * @param  callable(WordPressImport): bool  $one
     */
    private function work(WordPressImport $import, float $until, callable $one, string $finished, string $action): void
    {
        do {
            if (! $one($import)) {
                // An undo asked for while this request worked must not be overwritten.
                if (WordPressImport::query()->whereKey($import->id)->value('status') !== $import->status) {
                    return;
                }

                $import->status = $finished;
                $import->save();
                $this->activity->record($action, $import->file_name, actor: User::query()->find($import->created_by));

                return;
            }
        } while (microtime(true) < $until);

        $import->updated_at = now();
        $import->save();
    }
}
