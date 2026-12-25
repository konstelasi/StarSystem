<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * The published field now lives with the public models, so the address
     * table stops carrying a copy that nothing reads.
     */
    public function up(): void
    {
        $this->eachRoute(function (array $route): array {
            unset($route['published_field']);

            return $route;
        });
    }

    public function down(): void
    {
        $this->eachRoute(fn (array $route, array $published): array => [
            ...$route,
            'published_field' => $published[$route['model_id'] ?? 0] ?? null,
        ]);
    }

    /**
     * @param  callable(array<string, mixed>, array<int, string|null>): array<string, mixed>  $change  Given a row and every public model's published field, by model id.
     */
    private function eachRoute(callable $change): void
    {
        foreach (DB::table('ss_sites')->whereNotNull('settings')->get(['id', 'settings']) as $site) {
            $settings = json_decode($site->settings, true);
            $routes = $settings['frontend']['routes'] ?? [];

            if ($routes === []) {
                continue;
            }

            $published = array_column($settings['public_access']['models'] ?? [], 'published_field', 'model_id');
            $settings['frontend']['routes'] = array_map(fn (array $route) => $change($route, $published), $routes);

            DB::table('ss_sites')->where('id', $site->id)->update(['settings' => json_encode($settings)]);
        }
    }
};
