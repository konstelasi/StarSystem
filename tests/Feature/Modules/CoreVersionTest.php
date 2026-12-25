<?php

namespace Tests\Feature\Modules;

use App\Frontend\ThemeManifest;
use App\Modules\VersionConstraint;
use Tests\TestCase;

class CoreVersionTest extends TestCase
{
    public function test_modules_and_themes_are_checked_against_the_version_file(): void
    {
        $version = trim((string) file_get_contents(base_path('VERSION')));

        $this->assertSame(explode('-', $version)[0], config('modules.core_version'));
    }

    /**
     * Stops a release whose own default theme refuses it.
     */
    public function test_the_default_theme_accepts_this_version(): void
    {
        $theme = ThemeManifest::load(base_path('themes/default'));

        $this->assertTrue(VersionConstraint::satisfies(config()->string('modules.core_version'), $theme->requires));
    }
}
