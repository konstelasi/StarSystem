<?php

namespace Modules\Frontend\Start;

use App\Ai\AiException;
use App\Ai\Assistant;
use App\Ai\Prompt;
use App\Sites\CurrentSite;
use Illuminate\Support\Str;

/**
 * Proposes the pages of a new website from what a person says about the
 * business, a title and a purpose for each. Nothing is saved.
 */
final class SitePlanner
{
    public const MOST_PAGES = 6;

    public const LONGEST_TITLE = 60;

    public const LONGEST_PURPOSE = 200;

    /** The pages the starter site already made, each proposed once at most. */
    private const MADE = ['home', 'about', 'contact'];

    public function __construct(
        private readonly Assistant $assistant,
        private readonly OwnFacts $facts,
        private readonly CurrentSite $site,
    ) {}

    /**
     * @return list<array{kind: 'home'|'about'|'contact'|'new', title: string, purpose: string}> The home page last.
     *
     * @throws AiException
     */
    public function plan(string $about): array
    {
        $answer = $this->assistant->ask(new Prompt($this->instructions(), ['request' => $about], $this->schema()));
        $pages = [];
        $titles = [];
        $kinds = [];

        foreach (is_array($answer['pages'] ?? null) ? $answer['pages'] : [] as $raw) {
            if (! is_array($raw)) {
                continue;
            }

            $kind = in_array($raw['kind'] ?? null, self::MADE, true) && ! isset($kinds[$raw['kind']]) ? $raw['kind'] : 'new';
            $title = $this->line($raw['title'] ?? null, $about);

            // A title stands in the menu and in the address, so it holds no gap.
            if ($this->facts->hasGap($title)) {
                $title = $kind === 'new' ? '' : $this->word(Str::ucfirst($kind));
            }

            $title = $this->cut($title, self::LONGEST_TITLE);
            $same = Str::lower($title);

            if ($title === '' || isset($titles[$same])) {
                continue;
            }

            $titles[$same] = $kinds[$kind] = true;
            $pages[] = ['kind' => $kind, 'title' => $title, 'purpose' => $this->cut($this->line($raw['purpose'] ?? null, $about), self::LONGEST_PURPOSE)];
        }

        if ($pages === []) {
            throw AiException::because('The answer held no page to propose. Try again with a few more words.');
        }

        return $this->ordered($pages);
    }

    /**
     * No more than the most, without ever cutting one the starter made, and
     * the home page at the end.
     *
     * @param  list<array{kind: 'home'|'about'|'contact'|'new', title: string, purpose: string}>  $pages
     * @return list<array{kind: 'home'|'about'|'contact'|'new', title: string, purpose: string}>
     */
    private function ordered(array $pages): array
    {
        $spare = self::MOST_PAGES - count(array_filter($pages, fn (array $page) => $page['kind'] !== 'new'));
        $kept = [];
        $home = [];

        foreach ($pages as $page) {
            if ($page['kind'] === 'home') {
                $home[] = $page;
            } elseif ($page['kind'] !== 'new' || $spare-- > 0) {
                $kept[] = $page;
            }
        }

        return [...$kept, ...$home];
    }

    private function line(mixed $text, string $about): string
    {
        return is_string($text) ? $this->facts->keep(Str::squish($text), $about) : '';
    }

    private function cut(string $text, int $most): string
    {
        return $this->facts->dropCutGap(mb_substr($text, 0, $most));
    }

    /**
     * In the site's language, where the module has it.
     */
    private function word(string $text): string
    {
        return (string) __($text, [], $this->site->get()->locale ?: config()->string('app.locale'));
    }

    private function instructions(): string
    {
        return 'You propose the pages of a small new website for a business. "request" says in the person\'s own words what the business does. '
            .'Propose 3 to '.self::MOST_PAGES.' pages. Exactly one has the kind "home", one the kind "about" and one the kind "contact", and every other has the kind "new". '
            .'Give each a short title of at most '.self::LONGEST_TITLE.' characters, and as its purpose one sentence of at most '.self::LONGEST_PURPOSE.' characters that says what the page is for. '
            .'A purpose says which questions the page answers and claims nothing about the business. '
            .'Write titles and purposes in the language of the request. Invent no fact, price, name, review or figure, and propose no page that would be empty without ones the request doesn\'t give.';
    }

    /**
     * @return array<string, mixed>
     */
    private function schema(): array
    {
        $text = ['type' => 'string'];

        return Prompt::object([
            'pages' => ['type' => 'array', 'items' => Prompt::object(['kind' => $text, 'title' => $text, 'purpose' => $text])],
        ]);
    }
}
