<?php

namespace Modules\Screens;

use App\Modules\ModulePageProps;
use Illuminate\Http\Request;
use RuntimeException;

class OverviewProps implements ModulePageProps
{
    public function props(Request $request): array
    {
        if ($request->boolean('fail')) {
            throw new RuntimeException('The overview broke.');
        }

        return ['greeting' => 'Hello, '.$request->user()?->name];
    }
}
