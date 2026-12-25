<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Which models are public used to be read from the address table. Each of
     * its rows gives its model and its published field to the list that now
     * says so. A model already on that list keeps what it has there.
     */
    public function up(): void
    {
        $this->eachSite(function (array $settings): array {
            $rows = $settings['public_access']['models'] ?? [];
            $listed = array_column($rows, 'model_id');

            foreach ($settings['frontend']['routes'] ?? [] as $route) {
                $model = (int) ($route['model_id'] ?? 0);

                if ($model !== 0 && ! in_array($model, $listed, true)) {
                    $rows[] = ['model_id' => $model, 'published_field' => $route['published_field'] ?? null];
                    $listed[] = $model;
                }
            }

            if ($rows !== []) {
                $settings['public_access']['models'] = $rows;
            }

            return $settings;
        });
    }

    public function down(): void
    {
        $this->eachSite(function (array $settings): array {
            unset($settings['public_access']);

            return $settings;
        });
    }

    /**
     * @param  callable(array<string, mixed>): array<string, mixed>  $change
     */
    private function eachSite(callable $change): void
    {
        foreach (DB::table('ss_sites')->whereNotNull('settings')->get(['id', 'settings']) as $site) {
            $before = json_decode($site->settings, true);

            if (! is_array($before)) {
                continue;
            }

            $after = $change($before);

            if ($after !== $before) {
                DB::table('ss_sites')->where('id', $site->id)->update(['settings' => json_encode($after)]);
            }
        }
    }
};
