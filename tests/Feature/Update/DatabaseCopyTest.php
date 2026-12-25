<?php

namespace Tests\Feature\Update;

use App\Activity\ActivityAction;
use App\Backup\DatabaseCopy;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Activity;
use App\Models\Role;
use App\Models\SiteUser;
use App\Models\User;
use App\StarDust\TickPause;
use App\Update\MigrationRunner;
use App\Update\Updater;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use RuntimeException;
use Tests\TestCase;

/**
 * Who may download a copy of the database, and what the answer is. What is in
 * the file is compared with the database in DatabaseRestoreTest.
 */
class DatabaseCopyTest extends TestCase
{
    use RefreshDatabase;

    private string $work;

    protected function setUp(): void
    {
        parent::setUp();

        $this->work = sys_get_temp_dir().'/starsystem-copy-'.bin2hex(random_bytes(6));
        mkdir($this->work);

        $this->app->instance(Updater::class, new Updater(
            base_path(),
            $this->work,
            app(TickPause::class),
            app(MigrationRunner::class),
        ));
    }

    protected function tearDown(): void
    {
        @unlink($this->work.'/state.json');
        @rmdir($this->work);

        parent::tearDown();
    }

    private function owner(): User
    {
        $owner = User::factory()->installOwner()->create();
        $this->actingAs($owner)->withSession(['auth.password_confirmed_at' => time()]);

        return $owner;
    }

    private function fakeCopy(?Closure $write = null): void
    {
        $this->app->instance(DatabaseCopy::class, new class($write) extends DatabaseCopy
        {
            public function __construct(private readonly ?Closure $write) {}

            public function write(Closure $out): void
            {
                $this->write !== null ? ($this->write)($out) : $out("SELECT 1;\n");
            }
        });
    }

    private function copies(): int
    {
        return Activity::query()->withoutGlobalScopes()->where('action', ActivityAction::INSTALL_DATABASE_COPIED)->count();
    }

    public function test_only_the_install_owner_gets_a_copy_and_only_after_the_password(): void
    {
        $this->fakeCopy(fn () => $this->fail('A copy was made for someone who may not have one.'));

        $this->get(route('admin.updates.copy'))->assertRedirect(route('login'));

        $admin = User::factory()->create();
        SiteUser::query()->where('user_id', $admin->id)->update(['role_id' => Role::builtIn(Role::ADMINISTRATOR)->id]);
        $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()])
            ->get(route('admin.updates.copy'))->assertForbidden();

        $this->flushSession();
        $this->actingAs(User::factory()->installOwner()->create())
            ->get(route('admin.updates.copy'))->assertRedirect(route('password.confirm'));

        $this->assertSame(0, $this->copies());
    }

    public function test_the_copy_is_a_compressed_file_that_is_kept_nowhere(): void
    {
        $owner = $this->owner();
        $this->fakeCopy();

        $response = $this->get(route('admin.updates.copy'))->assertOk();

        $response->assertHeader('Content-Type', 'application/gzip');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertMatchesRegularExpression('/^attachment; filename=localhost-\d{4}-\d\d-\d\d-\d{4}\.sql\.gz$/', $response->headers->get('Content-Disposition'));
        $this->assertSame("SELECT 1;\n", gzdecode($response->streamedContent()));

        $this->assertSame(1, $this->copies());
        $this->assertSame($owner->id, Activity::query()->withoutGlobalScopes()->where('action', ActivityAction::INSTALL_DATABASE_COPIED)->value('actor_id'));
        $this->assertTrue(Cache::lock('database-copy', 1)->get(), 'The next copy would be refused.');
    }

    public function test_a_copy_that_fails_halfway_cannot_be_unpacked(): void
    {
        $this->owner();
        Exceptions::fake();
        $this->fakeCopy(function (Closure $out): void {
            $out(str_repeat("SELECT 1;\n", 1000));

            throw new RuntimeException('The server went away.');
        });

        $sent = $this->get(route('admin.updates.copy'))->assertOk()->streamedContent();

        $this->assertNotSame('', $sent);
        $this->assertFalse(@gzdecode($sent));
        Exceptions::assertReported(RuntimeException::class);
        $this->assertTrue(Cache::lock('database-copy', 1)->get());
    }

    public function test_it_is_refused_during_an_update_and_while_another_is_made(): void
    {
        $this->owner();
        $this->fakeCopy(fn () => $this->fail('A copy was made that should have been refused.'));

        $lock = Cache::lock('database-copy', 60);
        $this->assertTrue($lock->get());

        $this->get(route('admin.updates.copy'))
            ->assertRedirect(route('admin.updates'))
            ->assertSessionHasErrors(['copy' => 'A copy is being made already.']);
        $lock->release();

        file_put_contents($this->work.'/state.json', json_encode(['format' => 1, 'status' => 'running']));

        $this->get(route('admin.updates.copy'))
            ->assertRedirect(route('admin.updates'))
            ->assertSessionHasErrors(['copy' => 'An update is running. Try again when it is done.']);

        $this->assertSame(0, $this->copies());
    }

    public function test_coming_back_from_the_password_prompt_lands_on_the_page(): void
    {
        $this->owner();
        $this->fakeCopy(fn () => $this->fail('A script cannot save the file.'));

        $script = ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())];
        $this->get(route('admin.updates.copy'), $script)->assertRedirect(route('admin.updates'));
        $this->call('HEAD', route('admin.updates.copy'))->assertNoContent();

        $this->assertSame(0, $this->copies());
    }
}
