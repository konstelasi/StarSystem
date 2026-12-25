<?php

namespace App\AiApps\Protocol;

use stdClass;

/**
 * The tools one caller may use.
 */
interface Tools
{
    /**
     * Their definitions, in the order an app should see them.
     *
     * @return list<stdClass>
     */
    public function listed(): array;

    /**
     * @throws RpcError when there is no tool of that name
     */
    public function call(string $name, stdClass $arguments): ToolAnswer;
}
