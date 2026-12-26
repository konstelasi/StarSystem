<?php

namespace Modules\Shop;

use App\AiApps\Tools\AiTool;
use App\AiApps\Tools\ToolCall;

class SetStockTool implements AiTool
{
    public function answer(ToolCall $call): array
    {
        StockTool::$stock[$call->siteId][$call->arguments['code']] = $call->arguments['amount'];

        return ['code' => $call->arguments['code'], 'in_shop' => $call->arguments['amount']];
    }
}
