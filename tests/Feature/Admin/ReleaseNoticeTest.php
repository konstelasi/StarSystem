<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Update\ReleaseFeed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ReleaseNoticeTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_the_install_owner_may_ask(): void
    {
        $this->actingAs(User::factory()->create())->getJson(route('admin.updates.notice'))->assertForbidden();
    }

    public function test_it_names_a_newer_release_and_nothing_otherwise(): void
    {
        Http::preventStrayRequests();
        $this->actingAs(User::factory()->installOwner()->create());

        foreach (['999.0.0' => '999.0.0', '0.0.1' => null] as $offered => $answer) {
            Cache::put(ReleaseFeed::CACHE_KEY, ['release' => ['version' => (string) $offered, 'zip' => 'https://example.com/a.zip', 'sha256' => str_repeat('a', 64)]]);

            $this->getJson(route('admin.updates.notice'))->assertExactJson(['version' => $answer]);
        }
    }
}
