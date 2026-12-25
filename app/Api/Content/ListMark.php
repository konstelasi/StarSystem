<?php

namespace App\Api\Content;

use App\Api\Refusal;

/**
 * The next_cursor of a list: where the page before ended, and a seal over that
 * place and the list it belongs to. With another filter or sort the seal no
 * longer fits.
 *
 * The seal is keyed, because a list sorted by a field goes on from the value
 * the marked entry holds. A cursor anyone could write would tell where a
 * hidden entry stands in that order.
 */
final class ListMark
{
    public static function write(?string $place, string $list): ?string
    {
        return $place === null ? null : rtrim(strtr(base64_encode((string) json_encode(['p' => $place, 'q' => self::seal($place, $list)])), '+/', '-_'), '=');
    }

    /**
     * @throws Refusal
     */
    public static function read(mixed $cursor, string $list): string
    {
        $raw = is_string($cursor) ? base64_decode(strtr($cursor, '-_', '+/'), true) : false;
        $mark = $raw === false ? null : json_decode($raw, true);

        if (! is_array($mark) || ! is_string($mark['p'] ?? null) || ! is_string($mark['q'] ?? null) || ! hash_equals(self::seal($mark['p'], $list), $mark['q'])) {
            throw Refusal::cursor();
        }

        return $mark['p'];
    }

    private static function seal(string $place, string $list): string
    {
        return substr(hash_hmac('sha256', "{$place}\n{$list}", config()->string('app.key')), 0, 32);
    }
}
