<?php

namespace App\Ai\Providers;

use App\Ai\AiConnection;
use App\Ai\AiException;
use App\Ai\Answer;
use App\Ai\Prompt;

interface Provider
{
    /**
     * Sends one request and waits for the whole answer. It offers the model
     * no tools, so an answer is only ever text.
     *
     * @throws AiException when there is no complete answer to use
     */
    public function ask(AiConnection $connection, Prompt $prompt): Answer;
}
