<?php

namespace App\Sites;

/**
 * The languages a site's content can be said to be in, each named in itself.
 * It sets what browsers are told and how dates are written, and leaves the
 * admin in English.
 */
final class SiteLanguage
{
    public const NAMES = [
        'en' => 'English',
        'id' => 'Bahasa Indonesia',
        'ms' => 'Bahasa Melayu',
        'jv' => 'Basa Jawa',
        'ar' => 'العربية',
        'bn' => 'বাংলা',
        'cs' => 'Čeština',
        'da' => 'Dansk',
        'de' => 'Deutsch',
        'el' => 'Ελληνικά',
        'es' => 'Español',
        'fa' => 'فارسی',
        'fi' => 'Suomi',
        'fr' => 'Français',
        'he' => 'עברית',
        'hi' => 'हिन्दी',
        'hu' => 'Magyar',
        'it' => 'Italiano',
        'ja' => '日本語',
        'ko' => '한국어',
        'nl' => 'Nederlands',
        'no' => 'Norsk',
        'pl' => 'Polski',
        'pt' => 'Português',
        'pt-BR' => 'Português (Brasil)',
        'ro' => 'Română',
        'ru' => 'Русский',
        'sv' => 'Svenska',
        'th' => 'ไทย',
        'tl' => 'Filipino',
        'tr' => 'Türkçe',
        'uk' => 'Українська',
        'ur' => 'اردو',
        'vi' => 'Tiếng Việt',
        'zh-CN' => '简体中文',
        'zh-TW' => '繁體中文',
    ];

    /**
     * The choices of a select. A stored code that isn't in the list is offered
     * under its own name, so saving the page doesn't change it.
     *
     * @return list<array{code: string, name: string}>
     */
    public static function options(?string $current = null): array
    {
        $names = self::NAMES;

        if ($current !== null && $current !== '' && ! isset($names[$current])) {
            $names[$current] = $current;
        }

        return array_map(
            fn (string $code, string $name) => ['code' => $code, 'name' => $name],
            array_keys($names),
            array_values($names),
        );
    }
}
