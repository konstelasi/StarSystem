<?php

namespace Modules\Shop;

use App\AiApps\Tools\AiTool;
use App\AiApps\Tools\ToolCall;
use Closure;

class ProbeTool implements AiTool
{
    /** @var (Closure(ToolCall): array<array-key, mixed>)|null */
    public static ?Closure $does = null;

    public function answer(ToolCall $call): array
    {
        return self::$does === null ? [] : (self::$does)($call);
    }
}
