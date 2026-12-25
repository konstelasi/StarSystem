<?php

namespace App\Api\Http;

use App\Api\ApiCaller;
use App\Api\Content\ContentReader;
use App\Api\Content\ListQuery;
use Illuminate\Http\Request;

final class EntryController
{
    public function __construct(
        private readonly ContentReader $reader,
        private readonly ApiBody $body,
    ) {}

    public function index(Request $request, string $model): ApiAnswer
    {
        return new ApiAnswer($this->reader->entries(ApiCaller::of($request), $model, $this->body->query($request, ListQuery::NAMES)));
    }

    public function show(Request $request, string $model, string $id): ApiAnswer
    {
        $query = $this->body->query($request, ['fields']);

        return new ApiAnswer($this->reader->entry(ApiCaller::of($request), $model, self::id($id), $query['fields'] ?? null));
    }

    /**
     * An id has one way of being written, so 041 is no entry. Nothing has the
     * id 0, and asking for it ends in the same answer as any other that is
     * missing.
     */
    private static function id(string $id): int
    {
        return ctype_digit($id) && (string) (int) $id === $id ? (int) $id : 0;
    }
}
