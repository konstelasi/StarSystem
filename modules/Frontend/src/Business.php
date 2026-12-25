<?php

namespace Modules\Frontend;

/**
 * Who runs the site and how to reach them, as written on the Website page. All of
 * it is optional, and what is empty is left out wherever it would show.
 *
 * Opening hours are text in the owner's own words. Search engines want them
 * in a strict notation that "Closed on public holidays" can't be put in, so
 * they are shown to people and kept out of the structured data.
 */
final class Business
{
    public const MOST_ADDRESS = 300;

    public const MOST_PHONE = 40;

    public const MOST_EMAIL = 254;

    public const MOST_HOURS = 500;

    public const MOST_LINKS = 8;

    public const MOST_LINK = 200;

    /**
     * @param  list<string>  $links  Full web addresses.
     */
    public function __construct(
        public readonly string $address = '',
        public readonly string $phone = '',
        public readonly string $email = '',
        public readonly string $hours = '',
        public readonly array $links = [],
    ) {}

    public static function fromStored(mixed $stored): self
    {
        $stored = is_array($stored) ? $stored : [];
        $text = fn (string $key) => is_string($stored[$key] ?? null) ? $stored[$key] : '';
        $links = is_array($stored['links'] ?? null) ? $stored['links'] : [];

        return new self(
            $text('address'),
            $text('phone'),
            $text('email'),
            $text('hours'),
            array_values(array_filter($links, fn (mixed $link) => is_string($link) && self::isWebAddress($link))),
        );
    }

    /**
     * What the Website page sent, tidied. The links come as one line each.
     *
     * @param  array<array-key, mixed>  $input
     */
    public static function fromInput(array $input): self
    {
        $text = fn (string $key) => is_string($input[$key] ?? null) ? $input[$key] : '';

        return new self(
            self::lines($text('address')),
            PlainText::oneLine($text('phone')),
            PlainText::oneLine($text('email')),
            self::lines($text('hours')),
            array_map(
                // People often leave out the start of an address.
                fn (string $link) => str_contains($link, '://') ? $link : 'https://'.$link,
                array_values(array_filter(explode("\n", self::lines($text('links'))))),
            ),
        );
    }

    /**
     * What is wrong with the links, or null when they can be saved.
     */
    public function linkProblem(): ?string
    {
        if (count($this->links) > self::MOST_LINKS) {
            return 'You can add up to '.self::MOST_LINKS.' links.';
        }

        foreach ($this->links as $link) {
            if (mb_strlen($link) > self::MOST_LINK || ! self::isWebAddress($link)) {
                return 'Each line has to be one web address, such as https://www.instagram.com/yourname.';
            }
        }

        return null;
    }

    /**
     * @return array{address: string, phone: string, email: string, hours: string, links: list<string>}
     */
    public function toArray(): array
    {
        return ['address' => $this->address, 'phone' => $this->phone, 'email' => $this->email, 'hours' => $this->hours, 'links' => $this->links];
    }

    /**
     * A tel address for the phone number, or "" when what was typed isn't a
     * number somebody's phone could dial.
     */
    public function phoneUrl(): string
    {
        if (preg_match('/^\+?[0-9()][0-9 ().\-]*$/', $this->phone) !== 1) {
            return '';
        }

        // "+62 (0) 21" shows the zero that is dialled only inside the country.
        $number = str_starts_with($this->phone, '+') ? str_replace('(0)', '', $this->phone) : $this->phone;
        $digits = preg_replace('/\D/', '', $number) ?? '';

        return strlen($digits) < 3 || strlen($digits) > 15 ? '' : 'tel:'.(str_starts_with($number, '+') ? '+' : '').$digits;
    }

    /**
     * A mailto address for the email, or "" when it isn't an email address.
     */
    public function emailUrl(): string
    {
        // Encoded so that a "?" in it can't add a subject or a copy.
        return filter_var($this->email, FILTER_VALIDATE_EMAIL) === false
            ? ''
            : 'mailto:'.str_replace('%40', '@', rawurlencode($this->email));
    }

    /**
     * The `business` variable of a theme's templates.
     *
     * @return array{address: string, phone: string, phone_url: string, email: string, email_url: string, hours: string, links: list<array{label: string, url: string}>}
     */
    public function forTheme(): array
    {
        return [
            'address' => $this->address,
            'phone' => $this->phone,
            'phone_url' => $this->phoneUrl(),
            'email' => $this->email,
            'email_url' => $this->emailUrl(),
            'hours' => $this->hours,
            'links' => array_map(fn (string $link) => [
                'label' => preg_replace('/^www\./i', '', (string) parse_url($link, PHP_URL_HOST)) ?? $link,
                'url' => $link,
            ], $this->links),
        ];
    }

    /**
     * What can be said of the business in the vocabulary of schema.org. The
     * email and the phone number are left out unless they are real ones.
     *
     * @return array<string, string|list<string>>
     */
    public function facts(): array
    {
        return array_filter([
            'address' => str_replace("\n", ', ', $this->address),
            'telephone' => $this->phoneUrl() === '' ? '' : $this->phone,
            'email' => $this->emailUrl() === '' ? '' : $this->email,
            'sameAs' => $this->links,
        ]);
    }

    /**
     * A name before an "@" isn't allowed. It is how an email address, or an
     * address that only looks like another site's, gets in.
     */
    private static function isWebAddress(string $link): bool
    {
        return filter_var($link, FILTER_VALIDATE_URL) !== false
            && preg_match('~^https?://[^/?#@]+\.[^/?#@]+([/?#]|$)~i', $link) === 1;
    }

    /**
     * The lines that hold something, without the space around them.
     */
    private static function lines(string $text): string
    {
        $lines = array_map(PlainText::oneLine(...), preg_split('/\R/u', $text) ?: []);

        return implode("\n", array_filter($lines, fn (string $line) => $line !== ''));
    }
}
