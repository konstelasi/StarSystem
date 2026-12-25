<?php

namespace Tests\Feature\Website;

use App\StarDust\DailyJobs;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CrossSite;
use Tests\TestCase;

/**
 * The messages visitors sent, as the admin lists them and as time removes them.
 * Nothing here needs StarDust.
 */
class MessagesPageTest extends TestCase
{
    use CrossSite, RefreshDatabase;

    /**
     * No module is switched on here, so this also shows that switching the
     * website module off doesn't keep messages for longer.
     */
    public function test_messages_older_than_a_year_are_deleted_on_every_site()
    {
        $old = [$this->message($this->defaultSite()->id, 366), $this->message($this->makeSite('other.test')->id, 400)];
        $kept = $this->message($this->defaultSite()->id, 364);

        while (app(DailyJobs::class)->runNext() !== null) {
            // One job a call, so call until none is owed.
        }

        $this->assertSame([], DB::table('ss_visitor_messages')->whereIn('id', $old)->pluck('id')->all());
        $this->assertSame([$kept], DB::table('ss_visitor_messages')->pluck('id')->all());
    }

    private function message(int $site, int $daysAgo): int
    {
        return (int) DB::table('ss_visitor_messages')->insertGetId([
            'tenant_id' => $site,
            'name' => 'Sari',
            'email' => 'sari@mail.example',
            'message' => 'Do you bake for weddings?',
            'page' => 'contact',
            'created_at' => now()->subDays($daysAgo),
        ]);
    }
}
