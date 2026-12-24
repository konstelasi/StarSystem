<?php

namespace App\PublicAccess;

use App\Schema\SchemaGuards;
use Illuminate\Support\ServiceProvider;

class PublicAccessServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // After the guards modules add, so one that shows the model somewhere
        // gets to say where before this one speaks.
        $this->app->make(SchemaGuards::class)->add('public_access', PublicAccessGuard::class, 20);
    }
}
