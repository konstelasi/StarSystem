<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A relation field keeps the model it points at under the setting `target`
 * instead of `link`. Only StarSystem's records change. The values entries
 * hold are ids, and they stay as they are.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->rename('link', 'target');
    }

    public function down(): void
    {
        $this->rename('target', 'link');
    }

    private function rename(string $from, string $to): void
    {
        foreach (DB::table('ss_fields')->where('type', 'relation')->whereNotNull('settings')->lazyById() as $field) {
            $settings = $this->renamed(json_decode($field->settings, true), $from, $to);

            if ($settings !== null) {
                DB::table('ss_fields')->where('id', $field->id)->update(['settings' => json_encode($settings)]);
            }
        }

        // A save that stopped partway replays these settings when it is
        // finished, so what it still has to write is renamed too.
        $unfinished = DB::table('ss_schema_changes')
            ->whereIn('status', ['pending', 'failed', 'blocked'])
            ->whereIn('op', ['metadata', 'add', 'retype']);

        foreach ($unfinished->lazyById() as $change) {
            $payload = json_decode((string) $change->payload, true);
            $changed = false;

            if (! is_array($payload)) {
                continue;
            }

            if ($change->op === 'metadata') {
                foreach ($payload['fields'] ?? [] as $uuid => $columns) {
                    if (($settings = $this->renamed($columns['settings'] ?? null, $from, $to)) !== null) {
                        $payload['fields'][$uuid]['settings'] = $settings;
                        $changed = true;
                    }
                }
            } elseif ($change->op === 'add') {
                if (($settings = $this->renamed($payload['field']['settings'] ?? null, $from, $to)) !== null) {
                    $payload['field']['settings'] = $settings;
                    $changed = true;
                }
            } elseif (($settings = $this->renamed($payload['settings'] ?? null, $from, $to)) !== null) {
                $payload['settings'] = $settings;
                $changed = true;
            }

            if ($changed) {
                DB::table('ss_schema_changes')->where('id', $change->id)->update(['payload' => json_encode($payload)]);
            }
        }
    }

    /**
     * The settings with the key renamed, or null when they don't hold it.
     *
     * @return array<array-key, mixed>|null
     */
    private function renamed(mixed $settings, string $from, string $to): ?array
    {
        if (! is_array($settings) || ! array_key_exists($from, $settings)) {
            return null;
        }

        $settings[$to] = $settings[$from];
        unset($settings[$from]);

        return $settings;
    }
};
