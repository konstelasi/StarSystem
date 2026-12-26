<?php

namespace App\Activity;

use App\Access\AbilityRegistry;
use App\Access\KeyAbility;
use App\Models\Activity;
use Carbon\CarbonInterval;

/**
 * Puts the details stored with a log row into short phrases for the
 * Activity page, such as "Editor to Viewer" or "added Edit entries".
 *
 * Rows keep their details as plain data, so the wording can change later
 * without a migration.
 */
final class ActivityDescriber
{
    /**
     * @return list<string>
     */
    public static function details(Activity $row): array
    {
        $with = $row->properties ?? [];

        return match ($row->action) {
            ActivityAction::USER_ROLE_CHANGED => self::roleChange($with),
            ActivityAction::USER_REMOVED => self::role($with, 'was'),
            ActivityAction::USER_JOINED,
            ActivityAction::INVITE_SENT,
            ActivityAction::INVITE_RESENT,
            ActivityAction::INVITE_WITHDRAWN => self::role($with, 'as'),
            ActivityAction::ROLE_CREATED => self::created($with),
            ActivityAction::ROLE_UPDATED => self::updated($with),
            ActivityAction::ROLE_DUPLICATED => self::copied($with),
            ActivityAction::TWO_FACTOR_REQUIREMENT_CHANGED => self::twoFactor($with),
            ActivityAction::KEY_CREATED,
            ActivityAction::KEY_UPDATED => self::key($with),
            ActivityAction::KEY_ROTATED => self::rotated($with),
            ActivityAction::AI_APP_CONNECTED,
            ActivityAction::AI_APP_RENEWED => self::aiApp($with),
            ActivityAction::WEBHOOK_ADDED,
            ActivityAction::WEBHOOK_SWITCHED,
            ActivityAction::WEBHOOK_DELETED => self::webhook($with),
            ActivityAction::SITE_UPDATED => self::site($with),
            ActivityAction::INSTALL_KEEPING_CHANGED => self::keeping($with),
            ActivityAction::MODEL_CREATED,
            ActivityAction::MODEL_UPDATED => self::strings($with, 'changes'),
            ActivityAction::HISTORY_UPDATED => self::history($with),
            ActivityAction::ENTRY_HISTORY_DELETED => self::forgotten($with),
            ActivityAction::MODEL_MADE_PUBLIC,
            ActivityAction::PUBLISHED_BOX_CHANGED => self::publishedBox($with),
            ActivityAction::AI_CONNECTED => self::ai($with),
            ActivityAction::PREVIEW_ADDRESS_SET,
            ActivityAction::PREVIEW_ADDRESS_REMOVED => self::preview($with),
            ActivityAction::SESSIONS_ENDED,
            ActivityAction::USER_SIGNED_OUT => self::devices($with),
            ActivityAction::USER_RESET_LINK => self::resetLink($with),
            ActivityAction::INSTALL_RESET_LINK => [($with['emailed'] ?? false) === true ? 'emailed to them' : 'link shown to the owner'],
            ActivityAction::ACCOUNT_UPDATED,
            ActivityAction::ACCOUNT_EMAIL_REQUESTED => self::account($with),
            ActivityAction::INSTALL_UPDATE_STARTED,
            ActivityAction::INSTALL_UPDATE_FINISHED,
            ActivityAction::INSTALL_UPDATE_FAILED => self::versions($with),
            default => [],
        };
    }

    /**
     * The host only, since the rest of the address can be a secret.
     *
     * @param  array<string, mixed>  $with
     * @return list<string>
     */
    private static function webhook(array $with): array
    {
        $host = self::string($with, 'host');

        return [
            ...(array_key_exists('active', $with) ? [$with['active'] === true ? 'turned on' : 'turned off'] : []),
            ...($host === null ? [] : ["calls {$host}"]),
        ];
    }

    /**
     * @param  array<string, mixed>  $with
     * @return list<string>
     */
    private static function preview(array $with): array
    {
        $host = self::string($with, 'host');

        return $host === null ? [] : ["opens on {$host}"];
    }

    /**
     * The host name, since an app can give itself any name.
     *
     * @param  array<string, mixed>  $with
     * @return list<string>
     */
    private static function aiApp(array $with): array
    {
        $host = self::string($with, 'host');

        return $host === null ? [] : ["from {$host}"];
    }

    /**
     * @param  array<string, mixed>  $with
     * @return list<string>
     */
    private static function keeping(array $with): array
    {
        $what = self::string($with, 'what');
        $days = $with['days'] ?? null;

        if ($what === null || ! is_int($days)) {
            return [];
        }

        return [match ($days) {
            0 => "{$what} kept for good",
            1 => "{$what} kept for 1 day",
            default => "{$what} kept for {$days} days",
        }];
    }

    /**
     * @param  array<string, mixed>  $with
     * @return list<string>
     */
    private static function site(array $with): array
    {
        $theme = self::string($with, 'theme');
        $addresses = self::strings($with, 'addresses');
        $name = self::string($with, 'name');
        $main = self::string($with, 'main_domain');
        $domains = self::strings($with, 'domains');
        $timezone = self::string($with, 'timezone');
        $language = self::string($with, 'language');

        return [
            ...(($with['starter'] ?? false) === true ? ['made the starter site'] : []),
            ...($name === null ? [] : ["name set to {$name}"]),
            ...($main === null ? [] : ["main domain set to {$main}"]),
            ...($domains === [] ? [] : ['domains set to '.implode(', ', $domains)]),
            ...($timezone === null ? [] : ["time zone set to {$timezone}"]),
            ...($language === null ? [] : ["language set to {$language}"]),
            ...($theme === null ? [] : ["theme set to {$theme}"]),
            ...(array_key_exists('description', $with) ? [self::string($with, 'description') === null ? 'description removed' : 'description changed'] : []),
            ...(array_key_exists('search', $with) ? [$with['search'] === true ? 'search engines may list the site' : 'search engines asked not to list the site'] : []),
            ...(array_key_exists('assistants', $with) ? [$with['assistants'] === true ? 'pages offered to AI assistants as plain text' : 'pages no longer offered to AI assistants as plain text'] : []),
            ...(array_key_exists('logo', $with) ? [self::string($with, 'logo') === null ? 'logo removed' : 'logo changed'] : []),
            ...(array_key_exists('color', $with) ? [self::string($with, 'color') === null ? 'color removed' : 'color set to '.self::string($with, 'color')] : []),
            ...(array_key_exists('business', $with) ? ['business details changed'] : []),
            ...(array_key_exists('contact', $with) ? ['contact form changed'] : []),
            ...(array_key_exists('old_addresses', $with) ? ['old addresses changed'] : []),
            ...(array_key_exists('menu', $with) ? ['order of the menu changed'] : []),
            ...(array_key_exists('addresses', $with) ? [$addresses === [] ? 'no models published' : 'addresses set to '.implode(', ', $addresses)] : []),
        ];
    }

    /**
     * @param  array<string, mixed>  $with
     * @return list<string>
     */
    private static function history(array $with): array
    {
        $days = (int) ($with['days'] ?? 0);
        $count = (int) ($with['count'] ?? 0);

        return [$days === 0 ? 'for good' : 'for '.$days.($days === 1 ? ' day' : ' days'), "at most {$count} of each entry"];
    }

    /**
     * @param  array<string, mixed>  $with
     * @return list<string>
     */
    private static function forgotten(array $with): array
    {
        $count = (int) ($with['versions'] ?? 0);

        return ['entry '.(int) ($with['entry'] ?? 0), $count === 1 ? '1 version removed' : "{$count} versions removed"];
    }

    /**
     * @param  array<string, mixed>  $with
     * @return list<string>
     */
    private static function publishedBox(array $with): array
    {
        $box = self::string($with, 'published_box');

        return [$box === null ? 'showing every entry' : "showing entries with {$box} ticked"];
    }

    /**
     * @param  array<string, mixed>  $with
     * @return list<string>
     */
    private static function ai(array $with): array
    {
        $model = self::string($with, 'model');
        $provider = self::string($with, 'provider');

        return $model !== null && $provider !== null ? ["{$model} at {$provider}"] : [];
    }

    /**
     * @param  array<string, mixed>  $with
     * @return list<string>
     */
    private static function roleChange(array $with): array
    {
        $from = self::string($with, 'from');
        $to = self::string($with, 'to');

        return $from !== null && $to !== null ? ["{$from} to {$to}"] : [];
    }

    /**
     * @param  array<string, mixed>  $with
     * @return list<string>
     */
    private static function role(array $with, string $word): array
    {
        $role = self::string($with, 'role');

        return $role === null ? [] : ["{$word} {$role}"];
    }

    /**
     * @param  array<string, mixed>  $with
     * @return list<string>
     */
    private static function created(array $with): array
    {
        $count = count(self::strings($with, 'abilities'));
        $models = count(self::maps($with, 'models'));

        $lines = [match ($count) {
            0 => 'with no permissions',
            1 => 'with 1 permission',
            default => "with {$count} permissions",
        }];

        if ($models > 0) {
            $lines[] = $models === 1 ? 'and grants for 1 model' : "and grants for {$models} models";
        }

        return $lines;
    }

    /**
     * @param  array<string, mixed>  $with
     * @return list<string>
     */
    private static function updated(array $with): array
    {
        $lines = [];

        if (($old = self::string($with, 'renamed_from')) !== null) {
            $lines[] = "renamed from {$old}";
        }

        foreach (['added', 'removed'] as $key) {
            $abilities = self::strings($with, $key);

            if ($abilities !== []) {
                $lines[] = $key.' '.self::sentence(array_map(self::abilityLabel(...), $abilities));
            }
        }

        foreach (self::maps($with, 'models') as $label => $change) {
            foreach (['added', 'removed'] as $key) {
                $abilities = self::strings($change, $key);

                if ($abilities !== []) {
                    $lines[] = $key.' '.self::sentence(array_map(self::abilityLabel(...), $abilities))." on {$label}";
                }
            }
        }

        return $lines;
    }

    /**
     * A new key lists its permissions as a change does, since there is no
     * other place that keeps what it started with.
     *
     * @param  array<string, mixed>  $with
     * @return list<string>
     */
    private static function key(array $with): array
    {
        $lines = self::updated(['added' => $with['abilities'] ?? $with['added'] ?? [], ...$with]);

        foreach (['tools_added' => 'allowed the tools', 'tools_removed' => 'took away the tools'] as $key => $did) {
            $tools = self::strings($with, $key);

            if ($tools !== []) {
                $lines[] = "{$did} ".self::sentence($tools);
            }
        }

        $expires = self::string($with, 'expires');

        if ($expires !== null) {
            $lines[] = $expires === 'never' ? 'no longer expires' : "expires {$expires}";
        }

        return $lines;
    }

    /**
     * @param  array<string, mixed>  $with
     * @return list<string>
     */
    private static function rotated(array $with): array
    {
        $minutes = $with['overlap_minutes'] ?? null;

        if (! is_int($minutes)) {
            return [];
        }

        return [$minutes === 0 ? 'the old secret stopped at once' : 'the old secret works for another '.CarbonInterval::minutes($minutes)->cascade()->locale('en')->forHumans()];
    }

    /**
     * @param  array<string, mixed>  $with
     * @return list<string>
     */
    private static function copied(array $with): array
    {
        $from = self::string($with, 'from');

        return $from === null ? [] : ["from {$from}"];
    }

    /**
     * @param  array<string, mixed>  $with
     * @return list<string>
     */
    private static function devices(array $with): array
    {
        $count = $with['count'] ?? null;

        return is_int($count) ? [$count === 1 ? '1 device' : "{$count} devices"] : [];
    }

    /**
     * @param  array<string, mixed>  $with
     * @return list<string>
     */
    private static function resetLink(array $with): array
    {
        return [($with['emailed'] ?? false) === true ? 'emailed to them' : 'link shown to the administrator'];
    }

    /**
     * @param  array<string, mixed>  $with
     * @return list<string>
     */
    private static function twoFactor(array $with): array
    {
        $roles = self::strings($with, 'roles');

        return [$roles === [] ? 'no role has to use it now' : 'now required of '.self::sentence($roles)];
    }

    /**
     * @param  array<string, mixed>  $with
     * @return list<string>
     */
    private static function account(array $with): array
    {
        $lines = [];
        $changed = self::strings($with, 'changed');

        if ($changed !== []) {
            $lines[] = self::sentence($changed);
        }

        $from = self::string($with, 'email_from');
        $to = self::string($with, 'email_to');

        if ($from !== null && $to !== null) {
            $lines[] = "{$from} to {$to}";
        } elseif ($to !== null) {
            $lines[] = "to {$to}";
        }

        return $lines;
    }

    /**
     * @param  array<string, mixed>  $with
     * @return list<string>
     */
    private static function versions(array $with): array
    {
        $from = self::string($with, 'from');
        $to = self::string($with, 'to');

        return $from !== null && $to !== null ? ["{$from} to {$to}"] : [];
    }

    private static function abilityLabel(string $ability): string
    {
        return $ability === KeyAbility::ENTRIES_VIEW_PUBLISHED ? (string) KeyAbility::label($ability) : app(AbilityRegistry::class)->label($ability);
    }

    /**
     * "A", "A and B", or "A, B and C".
     *
     * @param  list<string>  $items
     */
    private static function sentence(array $items): string
    {
        if (count($items) <= 1) {
            return $items[0] ?? '';
        }

        $last = array_pop($items);

        return implode(', ', $items).' and '.$last;
    }

    /**
     * @param  array<string, mixed>  $with
     */
    private static function string(array $with, string $key): ?string
    {
        return isset($with[$key]) && is_string($with[$key]) && $with[$key] !== '' ? $with[$key] : null;
    }

    /**
     * The nested arrays under a key, such as the changes by model name.
     *
     * @param  array<string, mixed>  $with
     * @return array<string, array<string, mixed>>
     */
    private static function maps(array $with, string $key): array
    {
        $value = $with[$key] ?? [];
        $maps = [];

        foreach (is_array($value) ? $value : [] as $name => $inner) {
            if (is_array($inner)) {
                $maps[(string) $name] = $inner;
            }
        }

        return $maps;
    }

    /**
     * @param  array<string, mixed>  $with
     * @return list<string>
     */
    private static function strings(array $with, string $key): array
    {
        $value = $with[$key] ?? [];

        return is_array($value) ? array_values(array_filter($value, is_string(...))) : [];
    }
}
