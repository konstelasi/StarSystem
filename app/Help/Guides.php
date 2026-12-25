<?php

namespace App\Help;

use Illuminate\Support\Str;

/**
 * The guides in docs/, shown inside the admin. They are written to be read on
 * GitHub too, so they are plain Markdown and link each other by file name.
 */
class Guides
{
    private const GUIDES = [
        'ai-apps' => ['title' => 'Connect an AI assistant', 'file' => 'ai-apps.md'],
        'content-api' => ['title' => 'Use the content API', 'file' => 'content-api.md'],
        'modules' => ['title' => 'Write a module', 'file' => 'modules.md'],
        'themes' => ['title' => 'Make a theme', 'file' => 'themes.md'],
        'moving' => ['title' => 'Move to another host', 'file' => 'moving.md'],
    ];

    /**
     * @return array<string, string> The file of each guide by its name.
     */
    public function files(): array
    {
        return array_map(fn (array $guide) => base_path('docs/'.$guide['file']), self::GUIDES);
    }

    public function title(string $name): ?string
    {
        return self::GUIDES[$name]['title'] ?? null;
    }

    public function html(string $name): ?string
    {
        $file = $this->files()[$name] ?? null;

        if ($file === null) {
            return null;
        }

        $html = Str::markdown((string) file_get_contents($file), ['html_input' => 'strip', 'allow_unsafe_links' => false]);

        return (string) preg_replace_callback(
            '~<a href="([^"]*)"[^>]*>(.*?)</a>~s',
            fn (array $link) => $this->link($link[0], $link[1], $link[2]),
            $html,
        );
    }

    /**
     * A link out to the web stays, one to another guide points at its page,
     * and one to anything else in the source code is left as its words.
     */
    private function link(string $whole, string $href, string $text): string
    {
        if (preg_match('~^(https?:|mailto:)~i', $href) === 1) {
            return $whole;
        }

        foreach (self::GUIDES as $name => $guide) {
            if (Str::before($href, '#') === $guide['file']) {
                return '<a href="'.e(route('admin.guides.show', $name, false)).'">'.$text.'</a>';
            }
        }

        return $text;
    }
}
