<?php

namespace App\Api\Http;

use App\Access\Ability;
use App\Api\ApiCaller;
use App\Api\Content\ContentFiles;
use App\Api\Refusal;
use App\Api\RepeatMarks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;

final class FileController
{
    public function __construct(
        private readonly ContentFiles $files,
        private readonly ApiBody $body,
        private readonly RepeatMarks $repeats,
    ) {}

    public function index(Request $request): ApiAnswer
    {
        return new ApiAnswer($this->files->list(ApiCaller::of($request), $this->body->query($request, ContentFiles::NAMES)));
    }

    public function show(Request $request, string $id): ApiAnswer
    {
        $this->body->query($request);

        return new ApiAnswer($this->files->find(ApiCaller::of($request), $id));
    }

    public function update(Request $request, string $id): ApiAnswer
    {
        $caller = ApiCaller::of($request);
        $this->files->expect($caller, Ability::MEDIA_UPDATE);
        $this->body->query($request);
        $sent = $this->body->json($request, ['alt']);

        if (! array_key_exists('alt', $sent)) {
            throw Refusal::validation([['pointer' => '/body/alt', 'message' => 'alt is required. null or an empty text removes it.']]);
        }

        return new ApiAnswer($this->files->describe($caller, $id, $sent['alt']));
    }

    public function store(Request $request): JsonResponse
    {
        $caller = ApiCaller::of($request);
        $this->files->expect($caller, Ability::MEDIA_UPLOAD);
        $this->body->query($request);

        if (! ApiBody::isMultipart($request)) {
            throw Refusal::contentType('multipart/form-data');
        }

        $sent = $request->request->all();
        $this->body->onlyKnown([...$sent, ...$request->files->all()], ['file', 'folder', 'alt'], 'body');
        $file = $request->file('file');

        // The bytes of the file, since the body itself is gone once PHP has
        // read a form.
        $asked = (string) json_encode([
            'upload',
            $sent['folder'] ?? null,
            $sent['alt'] ?? null,
            $file instanceof UploadedFile && $file->isValid() ? [$file->getClientOriginalName(), hash_file('sha256', (string) $file->getRealPath())] : null,
        ], JSON_INVALID_UTF8_SUBSTITUTE);

        return $this->repeats->once($caller->key ?? throw Refusal::keyRequired(), $request->headers->get(RepeatMarks::HEADER), $asked, function () use ($caller, $sent, $file) {
            $answer = $this->files->upload($caller, $file, $sent['folder'] ?? null, $sent['alt'] ?? null);

            return new ApiAnswer($answer, 201, ['Location' => route('api.v1.files.show', ['id' => $answer['data']['id']])]);
        });
    }
}
