<?php

namespace App\AiApps\SignIn;

use Carbon\CarbonImmutable;

/**
 * What a person gives an app they connect.
 */
final readonly class Choice
{
    /**
     * @param  list<string>  $files  Permissions for the site's files.
     * @param  array<int, list<string>>  $models  Permissions on entries, by model id.
     * @param  int|null  $renews  The key to go on with, when the app was connected before.
     * @param  array<string, string>  $tools  The mark of each tool of a module, by name.
     */
    public function __construct(
        public string $name,
        public array $files,
        public array $models,
        public CarbonImmutable $expiresAt,
        public ?int $renews = null,
        public array $tools = [],
    ) {}
}
