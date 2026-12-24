<?php

namespace App\Ai;

use Illuminate\Support\ServiceProvider;

class AiServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(AddressGuard::class, fn () => new AddressGuard);
    }
}
