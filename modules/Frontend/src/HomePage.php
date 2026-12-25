<?php

namespace Modules\Frontend;

use App\Entries\EntryWritten;

/**
 * The page visitors find at "/", which the Website page names by its address.
 */
final class HomePage
{
    public function __construct(
        private readonly FrontendSettings $settings,
        private readonly FrontendRouter $router,
        private readonly RenamedPage $renamed,
    ) {}

    /**
     * Whether visitors find a home page. The router answers "home" for "/"
     * with or without one, so what counts is that it has an entry.
     */
    public function isShown(): bool
    {
        return $this->router->resolve('')->entry !== null;
    }

    /**
     * Keeps the setting with the home page when its address changes, so
     * visitors don't lose it.
     */
    public function follow(EntryWritten $event): void
    {
        $address = $this->settings->homeAddress();
        $new = $address === '' ? null : $this->renamed->from($event, $address);

        if ($new !== null) {
            $this->settings->moveHomePage($address, $new);
        }
    }
}
