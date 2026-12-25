<?php

namespace App\Ai;

use App\Sites\CurrentSite;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Counts the current site's AI requests by calendar month, in UTC.
 */
class AiUsage
{
    public function __construct(private readonly CurrentSite $site) {}

    /**
     * Counts one request, unless the month's limit is reached. One UPDATE
     * both checks and counts, so two requests at once can't both take the
     * last place.
     */
    public function take(int $limit): bool
    {
        DB::table('ss_ai_usage')->insertOrIgnore([
            'tenant_id' => $this->site->tenantId(),
            'month' => $this->month(),
        ]);

        return $this->row()->where('requests', '<', $limit)->increment('requests') === 1;
    }

    public function addTokens(int $input, int $output): void
    {
        $this->row()->incrementEach(['input_tokens' => max(0, $input), 'output_tokens' => max(0, $output)]);
    }

    /**
     * @return array{requests: int, inputTokens: int, outputTokens: int}
     */
    public function thisMonth(): array
    {
        $row = $this->row()->first();

        return [
            'requests' => (int) ($row->requests ?? 0),
            'inputTokens' => (int) ($row->input_tokens ?? 0),
            'outputTokens' => (int) ($row->output_tokens ?? 0),
        ];
    }

    private function row(): Builder
    {
        return DB::table('ss_ai_usage')->where('tenant_id', $this->site->tenantId())->where('month', $this->month());
    }

    private function month(): string
    {
        return now('UTC')->format('Y-m');
    }
}
