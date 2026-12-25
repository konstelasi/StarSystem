<?php

namespace App\Api\Http;

use App\Api\ApiCaller;
use App\Api\Content\ContentReader;
use Illuminate\Http\Request;

final class ModelController
{
    public function __construct(
        private readonly ContentReader $reader,
        private readonly ApiBody $body,
    ) {}

    public function index(Request $request): ApiAnswer
    {
        $this->body->query($request);

        return new ApiAnswer($this->reader->models(ApiCaller::of($request)));
    }

    public function show(Request $request, string $model): ApiAnswer
    {
        $this->body->query($request);

        return new ApiAnswer($this->reader->model(ApiCaller::of($request), $model));
    }
}
