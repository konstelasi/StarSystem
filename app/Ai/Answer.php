<?php

namespace App\Ai;

/**
 * What a provider sent back, complete but not yet checked.
 */
final class Answer
{
    public function __construct(
        public readonly string $text,
        public readonly int $inputTokens = 0,
        public readonly int $outputTokens = 0,
    ) {}

    /**
     * The JSON object in the answer. Some models wrap it in a code fence even
     * when told not to, so the outermost braces are what counts.
     *
     * @return array<string, mixed>
     *
     * @throws AiException
     */
    public function json(): array
    {
        $start = strpos($this->text, '{');
        $end = strrpos($this->text, '}');
        $json = $start === false || $end === false || $end < $start
            ? null
            : json_decode(substr($this->text, $start, $end - $start + 1), true, 32);

        if (! is_array($json) || array_is_list($json)) {
            throw AiException::because('The answer came back in a form StarSystem can\'t read. Try again, and if it keeps happening, a different model may do better.');
        }

        return $json;
    }
}
