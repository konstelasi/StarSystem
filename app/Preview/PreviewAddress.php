<?php

namespace App\Preview;

use App\AiApps\SiteAddress;
use App\Models\SchemaModel;
use App\PublicAccess\PublicAccess;
use App\Sites\CurrentSite;
use Illuminate\Support\Str;
use SensitiveParameter;

/**
 * The one page of a website built elsewhere that shows drafts, kept in the
 * current site's settings under `preview.address`. A site has one or none.
 *
 * Only a person's browser opens it, so an address inside a company's network
 * works too and UrlGuard has nothing to guard.
 */
final class PreviewAddress
{
    public const MOST_CHARACTERS = 500;

    private const NOT_FULL = 'Write a full address, such as https://www.example.com/preview.';

    public function __construct(
        private readonly CurrentSite $site,
        private readonly PublicAccess $public,
    ) {}

    public function get(): ?string
    {
        return $this->stored('address');
    }

    /**
     * A random text made each time an address is saved. Passes are signed with
     * it, so saving an address again after removing it brings none back.
     */
    public function mark(): ?string
    {
        return $this->stored('mark');
    }

    /**
     * The host of the address, with the port when it names one.
     */
    public function host(): ?string
    {
        $address = $this->get();

        if ($address === null) {
            return null;
        }

        $parts = parse_url($address);
        $port = isset($parts['port']) ? ":{$parts['port']}" : '';

        return ($parts['host'] ?? '').$port;
    }

    /**
     * Why $address can't be the preview address, or null when it can.
     */
    public function problem(string $address): ?string
    {
        // Spaces, control characters and backslashes are read differently by
        // different programs.
        if (strlen($address) > self::MOST_CHARACTERS
            || preg_match('/[\x00-\x20\x7F\\\\]/', $address) === 1
            || filter_var($address, FILTER_VALIDATE_URL) === false) {
            return self::NOT_FULL;
        }

        $parts = parse_url($address);
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower($parts['host'] ?? '');

        if ($host === '' || ! in_array($scheme, ['http', 'https'], true)) {
            return self::NOT_FULL;
        }

        if ($scheme === 'http' && ! SiteAddress::isLocal($host)) {
            return 'The address has to start with https. Only a website on your own computer can use http.';
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return 'Leave the user name and password out of the address.';
        }

        if (str_contains($address, '#')) {
            return 'Leave out the # and what follows it.';
        }

        parse_str($parts['query'] ?? '', $query);

        return array_key_exists('preview_code', $query) ? 'Leave out preview_code. StarSystem adds it.' : null;
    }

    /**
     * Saves an address that problem() had nothing against. False when it is
     * the one already saved, which changes nothing.
     */
    public function set(string $address): bool
    {
        $changed = false;

        $this->site->changeSettings(function (array $settings) use ($address, &$changed): array {
            if (($settings['preview']['address'] ?? null) !== $address) {
                $settings['preview'] = ['address' => $address, 'mark' => Str::random(16)];
                $changed = true;
            }

            return $settings;
        });

        return $changed;
    }

    /**
     * False when there was no address to remove.
     */
    public function forget(): bool
    {
        $changed = false;

        $this->site->changeSettings(function (array $settings) use (&$changed): array {
            $changed = isset($settings['preview']);
            unset($settings['preview']);

            return $settings;
        });

        return $changed;
    }

    /**
     * The address with the code added after what it has already.
     */
    public function with(#[SensitiveParameter] string $code): string
    {
        $address = (string) $this->get();

        return $address.(str_contains($address, '?') ? '&' : '?').'preview_code='.$code;
    }

    /**
     * The host that previews this model's entries, or null when they have no
     * preview: no address is saved, or the model isn't public.
     */
    public function hostFor(SchemaModel $model): ?string
    {
        return $this->get() === null || $this->public->forModel($model) === null ? null : $this->host();
    }

    private function stored(string $name): ?string
    {
        $value = $this->site->get()->settings['preview'][$name] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }
}
