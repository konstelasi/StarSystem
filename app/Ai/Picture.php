<?php

namespace App\Ai;

/**
 * A picture on its way to a provider, already small enough to send.
 */
final class Picture
{
    public function __construct(
        public readonly string $mime,
        public readonly string $bytes,
    ) {}

    public function base64(): string
    {
        return base64_encode($this->bytes);
    }
}
