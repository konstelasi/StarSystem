<?php

namespace Modules\Shop;

use App\AiApps\Tools\AiTool;
use App\AiApps\Tools\ToolCall;
use App\AiApps\Tools\ToolRefused;

class StockTool implements AiTool
{
    /** @var array<int, array<string, int>> By site, then product code. */
    public static array $stock = [];

    public function answer(ToolCall $call): array
    {
        $code = $call->arguments['code'];
        $amount = self::$stock[$call->siteId][$code] ?? throw new ToolRefused('No product has this code.', 'code');

        return ['code' => $code, 'in_shop' => $amount];
    }
}
