<?php

namespace Tests\Feature\Sites;

use App\AiApps\AiAppsSwitch;
use App\Entries\VersionLimits;
use App\Models\Site;
use App\PublicAccess\PublicAccess;
use App\Security\TwoFactorRequirement;
use App\Sites\CurrentSite;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Frontend\FrontendSettings;
use Tests\Concerns\CrossSite;
use Tests\Concerns\WithWebsiteModule;
use Tests\TestCase;

/**
 * Each feature keeps its own part of one settings column. A request that
 * loaded the site before somebody else saved must not put the old parts back.
 */
class SiteSettingsRaceTest extends TestCase
{
    use CrossSite, RefreshDatabase, WithWebsiteModule;

    private const ROW = ['model_id' => 1, 'published_field' => null];

    private Site $held;

    protected function setUp(): void
    {
        parent::setUp();

        $this->loadWebsiteModule();

        $this->defaultSite()->update(['settings' => ['public_access' => ['models' => [self::ROW]]]]);
        $this->held = $this->defaultSite()->fresh();
        app(CurrentSite::class)->set($this->held);
    }

    public function test_a_save_does_not_bring_back_a_model_made_private_meanwhile()
    {
        foreach ([
            'ai_apps' => fn () => app(AiAppsSwitch::class)->set(true),
            'two_factor_roles' => fn () => app(TwoFactorRequirement::class)->setRoleIds([1]),
            'entry_history' => fn () => app(VersionLimits::class)->save(30, 5),
            'frontend' => fn () => app(FrontendSettings::class)->save([]),
        ] as $key => $save) {
            $this->held->setAttribute('settings', ['public_access' => ['models' => [self::ROW]]])->syncOriginal();
            $this->saveElsewhere(['public_access' => ['models' => []]]);

            $save();

            $stored = $this->stored();
            $this->assertSame([], $stored['public_access']['models'], $key);
            $this->assertArrayHasKey($key, $stored);
            $this->assertEquals($stored, $this->held->settings, $key);
        }
    }

    public function test_making_a_model_private_keeps_what_others_saved_meanwhile()
    {
        $this->saveElsewhere(['public_access' => ['models' => [self::ROW]], 'ai_apps' => ['on' => false]]);
        $this->held->setAttribute('settings', ['public_access' => ['models' => [self::ROW]], 'ai_apps' => ['on' => true]])->syncOriginal();

        app(PublicAccess::class)->forget(1);

        $this->assertSame([], $this->stored()['public_access']['models']);
        $this->assertFalse($this->stored()['ai_apps']['on']);
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function saveElsewhere(array $settings): void
    {
        Site::query()->findOrFail($this->held->id)->update(['settings' => $settings]);
    }

    /**
     * @return array<string, mixed>
     */
    private function stored(): array
    {
        return Site::query()->findOrFail($this->held->id)->settings ?? [];
    }
}
