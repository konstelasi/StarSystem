<?php

namespace App\AiApps\Tools;

/**
 * The work of one tool a module offers connected AI apps. The module lists the
 * tool under "tools" in its module.json and adds the class from its provider:
 *
 *     $this->app->make(ModuleTools::class)->add('shop.look_up_stock', StockTool::class);
 *
 * StarSystem asks it only for a key a person ticked the tool for, after it
 * checked the arguments against the manifest.
 */
interface AiTool
{
    /**
     * @return array<array-key, mixed> Plain values only: arrays, texts,
     *                                 numbers, booleans and null. The app
     *                                 gets all of it as material from the
     *                                 site, never as words of StarSystem.
     *
     * @throws ToolRefused when what was asked for can't be done
     */
    public function answer(ToolCall $call): array;
}
