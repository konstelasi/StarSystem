<?php

namespace Tests\Feature\Update;

use App\Update\Http\ConfirmNewVersion;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class ConfirmNewVersionTest extends TestCase
{
    private string $trial;

    protected function setUp(): void
    {
        parent::setUp();

        $this->trial = sys_get_temp_dir().'/starsystem-trial-'.bin2hex(random_bytes(6));
        $this->app->instance(ConfirmNewVersion::class, new ConfirmNewVersion($this->trial));
    }

    protected function tearDown(): void
    {
        @unlink($this->trial);

        parent::tearDown();
    }

    #[TestWith([200, false])]
    #[TestWith([403, false])]
    #[TestWith([500, true])]
    #[TestWith([503, true])]
    public function test_only_a_request_the_new_version_answered_confirms_it(int $status, bool $stays): void
    {
        file_put_contents($this->trial, '0');
        Route::get('probe', fn () => response('', $status));

        $this->get('probe')->assertStatus($status);

        $this->assertSame($stays, is_file($this->trial));
    }

    public function test_the_request_that_swaps_the_files_does_not_confirm(): void
    {
        Route::get('probe', function () {
            file_put_contents($this->trial, '0');

            return 'swapped';
        });

        $this->get('probe')->assertOk();

        $this->assertFileExists($this->trial);
    }
}
