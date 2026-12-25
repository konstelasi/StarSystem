<?php

namespace Modules\Frontend\Blocks;

use App\Models\SchemaModel;
use App\PublicAccess\PublicAccess;
use App\PublicAccess\PublicEntries;
use Modules\Frontend\EntryPresenter;
use Modules\Frontend\FrontendSettings;
use Modules\Frontend\PresentedEntry;
use StarDust\Exception\FieldNotFilterableException;
use StarDust\Exception\FieldNotIndexedException;
use StarDust\Read\Entry;

/**
 * The newest published entries at an address of the site, as anyone may see
 * them. One page reads each list once, however many blocks ask for it.
 */
final class NewestEntries
{
    /** The most one block shows. */
    public const MOST = 12;

    /** @var array<string, list<PresentedEntry>> By the list's address. */
    private array $read = [];

    public function __construct(
        private readonly FrontendSettings $settings,
        private readonly PublicAccess $access,
        private readonly PublicEntries $public,
        private readonly EntryPresenter $presenter,
    ) {}

    /**
     * Forgets what was read, before another page is drawn.
     */
    public function forget(): void
    {
        $this->read = [];
    }

    /**
     * @param  string  $address  As the Website page holds it, such as "news". An unknown one gives nothing.
     * @return list<PresentedEntry>
     */
    public function of(string $address, int $count): array
    {
        $path = trim($address, " \t\n\r/");

        return array_slice($this->read[$path] ??= $this->read($path), 0, $count);
    }

    /**
     * @return list<PresentedEntry>
     */
    private function read(string $path): array
    {
        // The root holds pages and is no list.
        if ($path === '') {
            return [];
        }

        foreach ($this->settings->routes() as $route) {
            if ($route->path !== $path) {
                continue;
            }

            $model = SchemaModel::query()->find($route->modelId);
            $public = $model === null || $model->isDeleting() ? null : $this->access->forModel($model);

            if ($public === null) {
                return [];
            }

            try {
                $page = $this->public->page($model, $public, null, self::MOST);
            } catch (FieldNotIndexedException|FieldNotFilterableException $e) {
                // As on the list's own page, nothing is shown rather than drafts.
                report($e);

                return [];
            }

            return array_map(fn (Entry $row) => $this->presenter->outline($row, $model, $route), $page->rows);
        }

        return [];
    }
}
