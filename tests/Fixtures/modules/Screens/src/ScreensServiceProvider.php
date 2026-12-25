<?php

namespace Modules\Screens;

use App\Modules\ModuleServiceProvider;
use Illuminate\Support\Facades\Route;

class ScreensServiceProvider extends ModuleServiceProvider
{
    public function boot(): void
    {
        Route::middleware(['module-admin', $this->can('edit')])
            ->put('admin/pages/screens/save', fn () => back());
    }
}
