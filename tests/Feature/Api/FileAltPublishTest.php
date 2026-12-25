<?php

namespace Tests\Feature\Api;

use App\Access\Ability;
use App\AiApps\AiAppsSwitch;
use App\Entries\EntryManager;
use App\Files\File;
use App\Sites\CurrentSite;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CrossSite;
use Tests\Concerns\MakesApiContent;
use Tests\Concerns\SpeaksMcp;
use Tests\Concerns\UsesStarDust;
use Tests\TestCase;

/**
 * One long scenario, because a StarDust test costs a set-up and a drain
 * however small.
 */
class FileAltPublishTest extends TestCase
{
    use CrossSite, MakesApiContent, RefreshDatabase, SpeaksMcp, UsesStarDust;

    private const REFUSED = 'Published pages show this file, and this key may not publish. Ask someone who may.';

    private const APP_REFUSED = 'Published pages show this file, and this connection may not publish. Ask a person to change the alt text in the admin.';

    public function test_alt_text_on_published_pages_takes_publishing()
    {
        $this->openBakery();
        app(AiAppsSwitch::class)->set(true);

        $write = [Ability::ENTRIES_VIEW, Ability::ENTRIES_UPDATE];
        $publish = [...$write, Ability::ENTRIES_PUBLISH];
        // The first key sees no model at all, the second publishes posts only.
        $files = $this->keyFor([], [Ability::MEDIA_UPDATE]);
        $drafts = $this->keyFor([$this->posts->id => $write], [Ability::MEDIA_UPDATE]);
        $posts = $this->keyFor([$this->posts->id => $publish], [Ability::MEDIA_UPDATE]);
        $both = $this->keyFor([$this->posts->id => $publish, $this->authors->id => $publish], [Ability::MEDIA_UPDATE]);

        $photo = $this->photo();
        $api = fn (string $key, string $alt, ?File $file = null) => $this->api('PATCH', 'files/'.($file ?? $photo)->uuid, ['alt' => $alt], $key);
        $app = fn (string $key, string $alt) => $this->tool($key, 'update_file', ['id' => $photo->uuid, 'alt' => $alt], "https://{$this->site->domains[0]}");
        $allowed = function (string $key, string $alt) use ($api, $app, $photo) {
            $api($key, $alt)->assertOk()->assertJsonPath('data.alt', $alt);
            $this->assertSame("{$alt} again", $app($key, "{$alt} again")['site_content']['alt'] ?? null);
            $this->assertSame("{$alt} again", $photo->refresh()->alt);
        };
        $refused = function (string $key) use ($api, $app, $photo) {
            $stored = $photo->refresh()->alt;

            foreach (['Something else', ''] as $alt) {
                $api($key, $alt)->assertForbidden()->assertExactJson([
                    'code' => 'permission_denied', 'message' => self::REFUSED, 'pointer' => '/path/id', 'details' => ['permission' => 'publish'],
                ]);
                $answer = $app($key, $alt);
                $this->assertToolRefused($answer, 'permission_denied', '/arguments/id');
                $this->assertSame([self::APP_REFUSED, ['permission' => 'publish']], [$answer['message'], $answer['details']]);
            }

            $this->assertSame($stored, $photo->refresh()->alt);
        };

        // Nothing holds it, then only a draft and an entry of a private model.
        $allowed($files, 'Unused');
        $post = $this->add($this->posts, ['title' => 'Oven', 'cover' => $photo->uuid, 'published' => 0]);
        $this->add($this->orders, ['buyer' => $photo->uuid]);
        $allowed($files, 'In a draft');

        app(EntryManager::class)->update($this->posts, $post, ['title' => 'Oven', 'cover' => $photo->uuid, 'published' => 1]);
        $refused($files);
        $refused($drafts);
        $allowed($posts, 'On a published post');

        // The stored text sent again changes nothing.
        $stored = $photo->refresh()->alt;
        $api($drafts, "  {$stored}  ")->assertOk()->assertJsonPath('data.alt', $stored);
        $this->assertSame($stored, $app($drafts, $stored)['site_content']['alt'] ?? null);

        // Everything in Authors is public, so it takes publishing there too.
        $author = $this->add($this->authors, ['name' => $photo->uuid]);
        $refused($posts);
        $allowed($both, 'On two models');

        app(EntryManager::class)->trash($this->authors, app(EntryManager::class)->get($this->authors, $author));
        app(EntryManager::class)->trash($this->posts, app(EntryManager::class)->get($this->posts, $post));
        $allowed($files, 'In the trash');

        // The settings belong to no model, so publishing anywhere will do.
        app(CurrentSite::class)->changeSettings(fn (array $settings) => [...$settings, 'frontend' => ['logo' => $photo->uuid]]);
        $refused($files);
        $refused($drafts);
        $allowed($posts, 'The logo');
    }
}
