<?php

namespace Modules\Example;

/**
 * What the example module's listener saw, for tests to read.
 */
class Activity
{
    /** @var list<array{entry: int, site: int|null}> */
    public static array $saved = [];
}
