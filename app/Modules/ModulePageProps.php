<?php

namespace App\Modules;

use Illuminate\Http\Request;

/**
 * Gives one of a module's admin pages its data. The class named by the page's
 * "props" in module.json implements this. It is resolved from the container,
 * so its constructor can ask for what it needs.
 */
interface ModulePageProps
{
    /**
     * The props the page component receives. They are sent to the browser, so
     * leave out anything the signed-in account may not see.
     *
     * @return array<string, mixed>
     */
    public function props(Request $request): array;
}
