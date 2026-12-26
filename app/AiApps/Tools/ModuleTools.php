<?php

namespace App\AiApps\Tools;

use App\Hooks\Added;
use App\Hooks\ExtensionPoint;
use App\Modules\ModuleLoader;
use App\Modules\ModuleTool;
use App\Modules\SafeMode;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * The tools modules offer connected AI apps. A module lists each under "tools"
 * in its module.json, where its name, wording and inputs are, and adds its
 * class from its provider.
 *
 * Resolve it when it is needed, never while the app boots.
 *
 * @extends ExtensionPoint<AiTool>
 */
final class ModuleTools extends ExtensionPoint
{
    protected function type(): string
    {
        return AiTool::class;
    }

    protected function point(): string
    {
        return 'tools';
    }

    /**
     * A tool is listed under "tools", not under "points". StarSystem's own
     * tools don't come through here.
     */
    protected function allow(string $key): void
    {
        $owner = $this->owner() ?? throw new InvalidArgumentException("[{$key}] can't be added, because only a module adds a tool here.");
        $prefix = "{$owner->slug}.";

        // A key without the slug is refused when it is stored, with a
        // sentence about that.
        if (str_starts_with($key, $prefix) && ! in_array(substr($key, strlen($prefix)), $owner->tools, true)) {
            throw new InvalidArgumentException("{$owner->name} adds the tool {$key}, which its module.json doesn't list under \"tools\".");
        }
    }

    /**
     * The tools that can be used now, by the name apps know them by, module by
     * module in the order the manifest lists them. No module class is built.
     *
     * @return array<string, ModuleTool>
     */
    public function all(): array
    {
        $attached = [];

        foreach ($this->added() as $added) {
            $attached[$added->key] = true;
        }

        $tools = [];

        foreach (app(ModuleLoader::class)->loaded() as $manifest) {
            foreach ($manifest->tools as $tool) {
                if (isset($attached[$tool->key])) {
                    $tools[$tool->name] = $tool;
                }
            }
        }

        return $tools;
    }

    /**
     * Call it where a failure of the module is caught, since a constructor can
     * throw too.
     */
    public function handler(ModuleTool $tool): AiTool
    {
        return $this->build($this->of($tool));
    }

    public function failed(ModuleTool $tool, Throwable $e): void
    {
        $this->blame($this->of($tool), "Its tool {$tool->short} failed", $e);
    }

    /**
     * Notes a tool that kept an app waiting. The answer still goes out.
     */
    public function slow(ModuleTool $tool): void
    {
        $why = "Its tool {$tool->short} took longer than ".ToolCall::SECONDS.' seconds.';

        app(SafeMode::class)->note($tool->slug, $why, new RuntimeException($why));
    }

    private function of(ModuleTool $tool): Added
    {
        foreach ($this->added() as $added) {
            if ($added->key === $tool->key) {
                return $added;
            }
        }

        throw new RuntimeException("No module added the tool {$tool->key}.");
    }
}
