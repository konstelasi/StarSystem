<?php

namespace App\AiApps\Protocol;

/**
 * What a tool answers, whether it did what it was asked or refused.
 */
final readonly class ToolAnswer
{
    private function __construct(
        /** @var array<string, mixed> */
        private array $body,
        private bool $refused,
    ) {}

    /**
     * @param  array<string, mixed>  $body
     */
    public static function done(array $body): self
    {
        return new self($body, false);
    }

    /**
     * @param  array<string, mixed>  $refusal  In the shape every refusal of the content API has.
     */
    public static function refused(array $refusal): self
    {
        return new self($refusal, true);
    }

    /**
     * An app that knows structured answers reads those, and any other reads
     * the same JSON as text.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $text = json_encode($this->body, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);

        return [
            'content' => [['type' => 'text', 'text' => $text]],
            ...($this->refused ? ['isError' => true] : ['structuredContent' => $this->body, 'isError' => false]),
        ];
    }
}
