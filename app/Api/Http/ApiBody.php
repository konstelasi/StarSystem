<?php

namespace App\Api\Http;

use App\Api\Refusal;
use Illuminate\Http\Request;
use JsonException;
use stdClass;

/**
 * Reads the names an app sent, in the body or the query, and refuses any this
 * version doesn't list, so a typing mistake doesn't pass in silence.
 */
final class ApiBody
{
    /** Deep enough for any value a field stores. */
    private const DEPTH = 32;

    public function __construct(private readonly RefuseApiErrors $errors) {}

    /**
     * The JSON object in the body, objects inside it as arrays. An empty object
     * stays an object, so it isn't mistaken for an empty list.
     *
     * @param  list<string>  $known
     * @return array<string, mixed>
     */
    public function json(Request $request, array $known): array
    {
        $raw = $request->getContent();

        if ($raw !== '' && strtolower(trim(explode(';', (string) $request->headers->get('Content-Type'))[0])) !== 'application/json') {
            throw Refusal::contentType('application/json');
        }

        if (strlen($raw) > $this->errors->maxBytes()) {
            throw Refusal::tooLarge($this->errors->maxBytes());
        }

        if ($raw === '' && $known === []) {
            return [];
        }

        try {
            $body = json_decode($raw, false, self::DEPTH, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw Refusal::malformed("The body isn't valid JSON in UTF-8.");
        }

        if (! $body instanceof stdClass) {
            throw Refusal::malformed('The body has to be a JSON object.');
        }

        $values = get_object_vars($body);
        $this->onlyKnown($values, $known, 'body');

        return array_map(self::plain(...), $values);
    }

    /**
     * The query as it was sent, refused when it has a name that isn't listed.
     *
     * @param  list<string>  $known
     * @return array<string, mixed>
     */
    public function query(Request $request, array $known = []): array
    {
        // PHP drops what goes past this number, and a list with a condition
        // missing would show entries nobody asked for.
        if (substr_count((string) $request->server->get('QUERY_STRING'), '&') >= (int) ini_get('max_input_vars')) {
            throw Refusal::filter('too_many', 'This query has more values than the server reads.');
        }

        $this->refuseTwice((string) $request->server->get('QUERY_STRING'));
        $query = $request->query->all();

        foreach (array_keys($query) as $name) {
            if (! in_array((string) $name, $known, true)) {
                throw Refusal::query((string) $name, "\"{$name}\" is not a name this address takes in the query.");
            }
        }

        return $query;
    }

    /**
     * PHP keeps the last of two values under one name and says nothing. Only a
     * name that ends in [] is meant to come more than once.
     */
    private function refuseTwice(string $query): void
    {
        $seen = [];

        foreach (explode('&', $query) as $pair) {
            $name = urldecode(explode('=', $pair, 2)[0]);

            if ($name === '' || str_ends_with($name, '[]')) {
                continue;
            }

            if (isset($seen[$name])) {
                throw Refusal::query(explode('[', $name)[0], "\"{$name}\" is in the query twice.");
            }

            $seen[$name] = true;
        }
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @param  list<string>  $known
     */
    public function onlyKnown(array $values, array $known, string $part): void
    {
        foreach (array_keys($values) as $name) {
            if (! in_array((string) $name, $known, true)) {
                throw Refusal::malformed("\"{$name}\" is not a name this address takes in the body.", Refusal::at($part, $name));
            }
        }
    }

    public static function isMultipart(Request $request): bool
    {
        return str_starts_with(strtolower((string) $request->headers->get('Content-Type')), 'multipart/form-data');
    }

    /**
     * A decoded value with its objects as arrays. An empty object stays one,
     * since it would look like an empty list.
     */
    public static function plain(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $value = get_object_vars($value);

            if ($value === []) {
                return new stdClass;
            }
        }

        return is_array($value) ? array_map(self::plain(...), $value) : $value;
    }
}
