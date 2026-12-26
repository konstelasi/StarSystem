<?php

namespace Modules\Shop;

use App\AiApps\Tools\ModuleTools;
use App\Modules\ModuleServiceProvider;

class ShopServiceProvider extends ModuleServiceProvider
{
    public function boot(): void
    {
        $tools = $this->app->make(ModuleTools::class);

        $tools->add('shop.look_up_stock', StockTool::class);
        $tools->add('shop.set_stock', SetStockTool::class);
        $tools->add('shop.set_price', ProbeTool::class);
        $tools->add('shop.probe', ProbeTool::class);
    }
}
