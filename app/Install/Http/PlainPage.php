<?php

namespace App\Install\Http;

use Illuminate\Http\Response;

/**
 * A page that needs no views, built files, session or database, for a host
 * where StarSystem can't run the installer yet.
 */
final class PlainPage
{
    /**
     * @param  list<string>  $lines
     */
    public static function answer(string $title, array $lines, string $end): Response
    {
        $title = e($title);
        $items = collect($lines)->map(fn (string $line) => '<li>'.e($line).'</li>')->implode('');
        $end = e($end);

        return response(<<<HTML
            <!DOCTYPE html>
            <html lang="en">
            <head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Install StarSystem</title></head>
            <body style="font-family: system-ui, sans-serif; max-width: 40rem; margin: 3rem auto; padding: 0 1rem; line-height: 1.5">
            <h1 style="font-size: 1.25rem">{$title}</h1>
            <ul>{$items}</ul>
            <p>{$end}</p>
            </body>
            </html>
            HTML, 503);
    }
}
