<?php

namespace App\Schema\FieldTypes\Core;

use App\Schema\FieldTypes\FieldType;
use App\Schema\FieldTypes\Setting;
use Closure;

class UrlType extends FieldType
{
    /** A full web address. Any other scheme, such as javascript, would become a link on a page. */
    public const WEB_ADDRESS = '~\Ahttps?://[^\s]+\z~i';

    /** A path on this site. A second slash or a backslash would lead a browser to another host. */
    public const OWN_ADDRESS = '~\A/(?![/\\\\])[^\s\\\\]*\z~';

    public function key(): string
    {
        return 'url';
    }

    public function label(): string
    {
        return 'URL';
    }

    public function icon(): string
    {
        return 'link';
    }

    public function category(): string
    {
        return 'basic';
    }

    public function settings(): array
    {
        return [
            Setting::text('placeholder', 'Placeholder'),
            Setting::text('default', 'Default value'),
            Setting::boolean('own_site', 'Allow an address on this site', help: 'Such as /contact, besides a full address.'),
        ];
    }

    public function storage(array $settings): array
    {
        return ['declaredType' => 'string', 'canFilter' => true];
    }

    /**
     * Whether a page may link to the address.
     */
    public static function isLink(string $address): bool
    {
        return preg_match(self::WEB_ADDRESS, $address) === 1 || preg_match(self::OWN_ADDRESS, $address) === 1;
    }

    protected function valueRules(array $settings): array
    {
        if (! ($settings['own_site'] ?? false)) {
            return ['string', 'url:http,https', 'max:2048'];
        }

        return ['string', 'max:2048', function (string $attribute, mixed $value, Closure $fail) {
            if (is_string($value) && ! self::isLink($value)) {
                $fail('Write a full address such as https://example.com, or one on this site such as /contact.');
            }
        }];
    }
}
