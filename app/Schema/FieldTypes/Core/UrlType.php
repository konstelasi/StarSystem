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

    /** A number to call, with three digits or more. */
    public const PHONE_ADDRESS = '~\Atel:\+?(?:[().\-]*[0-9]){3,}[().\-]*\z~i';

    /** One email address to write to, with an encoded subject at most. A copy or a written message could surprise a visitor. */
    public const EMAIL_ADDRESS = '~\Amailto:[^\s@:;,?#&%/\\\\<>"]+@[^\s@:;,?#&%/\\\\<>".]+(?:\.[^\s@:;,?#&%/\\\\<>".]+)+(?:\?subject=(?:[a-z0-9._\~\-]|%(?:[2-689A-F][0-9A-F]|7[0-9A-E]))*)?\z~i';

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
            Setting::boolean('own_site', 'Allow an address on this site', help: 'Such as /contact, besides a full address. Links that call or write, such as tel:+62274123456 or mailto:hello@example.com, are allowed too.'),
        ];
    }

    public function storage(array $settings): array
    {
        return ['declaredType' => 'string', 'canFilter' => true];
    }

    public function normalize(mixed $value, array $settings = []): mixed
    {
        $value = parent::normalize($value, $settings);

        return is_string($value) ? self::tidy($value) : $value;
    }

    /**
     * A link as it is stored, from what a person typed. A phone number is
     * often written with spaces, dots, dashes or brackets, which its address
     * does without, and the subject of a mail link is percent-encoded. What
     * still is no link after that stays as typed.
     */
    public static function tidy(string $address): string
    {
        // A "&" or "#" would begin something besides the subject, so they are left to be refused.
        if (preg_match('~\A(mailto:[^?]*)\?subject=((?:[^&#%\p{Cc}]|%[0-9a-f]{2})*)\z~iu', $address, $mail) === 1) {
            $written = $mail[1].'?subject='.rawurlencode(rawurldecode($mail[2]));

            return preg_match(self::EMAIL_ADDRESS, $written) === 1 ? $written : $address;
        }

        if (strncasecmp($address, 'tel:', 4) !== 0) {
            return $address;
        }

        $number = substr($address, 4);

        // "+62 (0) 21" shows the zero that is dialled only inside the country.
        if (preg_match('~\A[\h(]*\+~u', $number) === 1) {
            $number = str_replace('(0)', '', $number);
        }

        $tidied = 'tel:'.(string) preg_replace('~[\h.()\-]+~u', '', $number);

        return preg_match(self::PHONE_ADDRESS, $tidied) === 1 ? $tidied : $address;
    }

    /**
     * Whether a page may link to the address.
     */
    public static function isLink(string $address): bool
    {
        foreach ([self::WEB_ADDRESS, self::OWN_ADDRESS, self::PHONE_ADDRESS, self::EMAIL_ADDRESS] as $pattern) {
            if (preg_match($pattern, $address) === 1) {
                return true;
            }
        }

        return false;
    }

    protected function valueRules(array $settings): array
    {
        if (! ($settings['own_site'] ?? false)) {
            return ['string', 'url:http,https', 'max:2048'];
        }

        return ['string', 'max:2048', function (string $attribute, mixed $value, Closure $fail) {
            if (! is_string($value)) {
                return;
            }

            $link = self::tidy($value);

            if (! self::isLink($link)) {
                $fail('Write a full address such as https://example.com, one on this site such as /contact, or a link such as tel:+62274123456 or mailto:hello@example.com.');
            } elseif ($link !== $value && mb_strlen($link) > 2048) {
                // Encoding makes it longer, and a stored link over the limit could not be saved again.
                $fail('This link is longer than 2,048 characters once its subject is encoded. Write a shorter subject.');
            }
        }];
    }
}
