<?php

namespace App\Api\Http;

use App\Access\Ability;
use App\Api\ApiCaller;
use App\Api\Content\ContentReader;
use App\Api\Content\ContentWriter;
use App\Api\Content\ListQuery;
use App\Api\Refusal;
use App\Api\RepeatMarks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use stdClass;

final class EntryController
{
    public function __construct(
        private readonly ContentReader $reader,
        private readonly ContentWriter $writer,
        private readonly ApiBody $body,
        private readonly RepeatMarks $repeats,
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

    public function store(Request $request, string $model): JsonResponse
    {
        $caller = ApiCaller::of($request);

        // Before the mark is looked up, so a key that lost the permission
        // doesn't get an old answer.
        $this->writer->expect($caller, $model, Ability::ENTRIES_CREATE);
        $this->body->query($request);
        $fields = self::fields($this->body->json($request, ['fields']));

        return $this->repeats->once(
            $caller->key ?? throw Refusal::keyRequired(),
            $request->headers->get(RepeatMarks::HEADER),
            "create\n{$model}\n{$request->getContent()}",
            function () use ($caller, $model, $fields) {
                $answer = $this->writer->create($caller, $model, $fields);

                return new ApiAnswer($answer, 201, ['Location' => route('api.v1.entries.show', ['model' => $model, 'id' => $answer['data']['id']])]);
            },
        );
    }

    public function update(Request $request, string $model, string $id): ApiAnswer
    {
        $caller = ApiCaller::of($request);
        $this->writer->expect($caller, $model, Ability::ENTRIES_UPDATE);
        $this->body->query($request);
        $sent = $this->body->json($request, ['fields', 'version']);
        $version = $sent['version'] ?? null;

        if ($version !== null && (! is_int($version) || $version < 1)) {
            throw Refusal::validation([['pointer' => '/body/version', 'message' => 'version is a whole number, the one the entry had when it was read.']]);
        }

        return new ApiAnswer($this->writer->update($caller, $model, self::id($id), self::fields($sent), $version));
    }

    public function trash(Request $request, string $model, string $id): ApiAnswer
    {
        $caller = $this->bare($request, $model, Ability::ENTRIES_TRASH);

        return new ApiAnswer($this->writer->trash($caller, $model, self::id($id)));
    }

    public function restore(Request $request, string $model, string $id): ApiAnswer
    {
        $caller = $this->bare($request, $model, Ability::ENTRIES_RESTORE);

        return new ApiAnswer($this->writer->restore($caller, $model, self::id($id)));
    }

    public function destroy(Request $request, string $model, string $id): Response
    {
        $caller = $this->bare($request, $model, Ability::ENTRIES_DELETE);
        $this->writer->delete($caller, $model, self::id($id));

        return new Response('', 204);
    }

    /**
     * For an address that takes nothing but itself.
     */
    private function bare(Request $request, string $model, string $ability): ApiCaller
    {
        $caller = ApiCaller::of($request);
        $this->writer->expect($caller, $model, $ability);
        $this->body->query($request);
        $this->body->json($request, []);

        return $caller;
    }

    /**
     * @param  array<string, mixed>  $sent
     * @return array<array-key, mixed>
     */
    private static function fields(array $sent): array
    {
        $fields = $sent['fields'] ?? throw Refusal::malformed('The body needs the name "fields", an object with a value for each field.', '/body/fields');

        if ($fields instanceof stdClass) {
            return [];
        }

        return is_array($fields) && ! array_is_list($fields) ? $fields : throw Refusal::malformed('fields has to be an object.', '/body/fields');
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
