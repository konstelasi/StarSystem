<?php

namespace App\AiApps;

use App\Sites\CurrentSite;

/**
 * Whether AI apps may connect to the current site, kept in its settings under
 * `ai_apps.on`. Off until somebody switches it on. While it is off, every
 * address for AI apps answers as if it didn't exist, and no key is revoked.
 */
final class AiAppsSwitch
{
    public function __construct(private readonly CurrentSite $site) {}

    public function isOn(): bool
    {
        return ($this->site->get()->settings['ai_apps']['on'] ?? false) === true;
    }

    public function set(bool $on): void
    {
        $site = $this->site->get();
        $settings = $site->settings ?? [];
        $apps = is_array($settings['ai_apps'] ?? null) ? $settings['ai_apps'] : [];

        $site->update(['settings' => [...$settings, 'ai_apps' => [...$apps, 'on' => $on]]]);
    }
}
