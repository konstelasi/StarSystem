<?php

namespace App\Settings;

use Illuminate\Support\Facades\DB;

/**
 * How long the install keeps activity rows and trash. The install owner sets
 * both on screen, because a shared-host owner won't edit a settings file.
 * Until they do, the config files decide.
 */
class KeepingTimes
{
    private const ACTIVITY = 'activity.keep_days';

    private const TRASH = 'trash_days';

    /**
     * Days an activity row is kept, or 0 to keep rows for good.
     */
    public function activityDays(): int
    {
        return $this->stored(self::ACTIVITY) ?? config()->integer('starsystem.activity.keep_days');
    }

    public function entryTrashDays(): int
    {
        return $this->stored(self::TRASH) ?? config()->integer('starsystem.entries.trash_days');
    }

    public function fileTrashDays(): int
    {
        return $this->stored(self::TRASH) ?? config()->integer('files.trash_days');
    }

    public function keepActivity(int $days): void
    {
        $this->store(self::ACTIVITY, $days);
    }

    /**
     * One time for both trashed entries and deleted files.
     */
    public function keepTrash(int $days): void
    {
        $this->store(self::TRASH, $days);
    }

    private function stored(string $name): ?int
    {
        $value = DB::table('ss_install_settings')->where('name', $name)->value('value');

        return $value === null ? null : (int) $value;
    }

    private function store(string $name, int $value): void
    {
        DB::table('ss_install_settings')->updateOrInsert(['name' => $name], ['value' => (string) $value]);
    }
}
