<?php

namespace Modules\Frontend\Blocks;

use App\Models\SchemaModel;
use App\PublicAccess\PublicAccess;
use App\PublicAccess\PublicEntries;
use Modules\Frontend\EntryPresenter;
use Modules\Frontend\FrontendRoute;
use Modules\Frontend\FrontendSettings;
use Modules\Frontend\OldAddress;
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
     * @param  string  $address  As a person writes it, such as "news", "/News" or the list's full web address.
     *                           A former one of a list counts, and an unknown one gives nothing.
     * @return list<PresentedEntry>
     */
    public function of(string $address, int $count): array
    {
        $path = mb_strtolower(trim((string) parse_url(trim($address), PHP_URL_PATH), '/'));
        // A pasted web address holds the folder StarSystem is installed in.
        $folder = mb_strtolower(trim((string) parse_url(url('/'), PHP_URL_PATH), '/'));

        if ($folder !== '' && str_starts_with($path, $folder.'/')) {
            $path = substr($path, strlen($folder) + 1);
        }

        return array_slice($this->read[$path] ??= $this->read($path), 0, $count);
    }

    /**
     * @return list<PresentedEntry>
     */
    private function read(string $path): array
    {
        // Anything else is no list's address, and the root holds pages.
        if (preg_match(FrontendSettings::ADDRESS_PATTERN, $path) !== 1) {
            return [];
        }

        $routes = collect($this->settings->routes());
        $route = $routes->first(fn (FrontendRoute $route) => $route->path === $path);

        if ($route === null) {
            // The list may have been given another address since the block was made.
            $moved = OldAddress::query()->where('path', $path)->whereNull('entry_id')->whereNull('target')->value('model_id');
            $route = $moved === null ? null : $routes->first(fn (FrontendRoute $route) => $route->modelId === (int) $moved && ! $route->isRoot());
        }

        if ($route === null) {
            return [];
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
}
