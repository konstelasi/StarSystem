<?php

namespace Modules\Frontend;

use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\PublicAccess\PublicEntries;
use App\PublicAccess\PublicModel;
use App\Sites\CurrentSite;
use Carbon\CarbonImmutable;
use StarDust\Exception\FieldNotFilterableException;
use StarDust\Exception\FieldNotIndexedException;
use StarDust\Exception\FieldNotSortableException;
use StarDust\Exception\InvalidCursorException;
use StarDust\Filter\Ast\LeafNode;
use StarDust\Read\EntryPage;
use StarDust\Read\NullPlacement;
use StarDust\Read\SortDirection;
use StarDust\Read\SortSpec;

/**
 * Reads a page of a list in the order its address asks for. Every reader of
 * a list goes through this, so the page, its Markdown copy, llms.txt and the
 * "Entries from a list" block agree.
 *
 * An order by a field puts entries without a value last, whichever way it
 * runs, and StarDust settles equal values by the entry's id, so no entry is
 * repeated or missed from one page to the next.
 */
final class ListOrder
{
    public function __construct(
        private readonly PublicEntries $public,
        private readonly CurrentSite $site,
    ) {}

    /**
     * @param  list<string>|null  $select
     *
     * @throws InvalidCursorException when $cursor isn't one issued for this order
     * @throws FieldNotFilterableException when the published field has no slot yet
     * @throws FieldNotIndexedException when the published field is still filling its slot
     */
    public function page(FrontendRoute $route, SchemaModel $model, PublicModel $public, ?string $cursor, int $size, ?array $select = null): EntryPage
    {
        /** @var SchemaField|null $field */
        $field = $route->orderField === null ? null : $model->fields->firstWhere('id', $route->orderField);

        if ($field !== null) {
            $direction = $route->orderDown ? SortDirection::Desc : SortDirection::Asc;
            // An entry without a date goes too, since StarDust can't ask for those in the same comparison.
            $match = $route->hidePast ? LeafNode::local($field->key, 'gte', $this->today($field)) : null;

            try {
                return $this->public->page($model, $public, $cursor, $size, $match, SortSpec::byField($field->key, $direction, NullPlacement::Last), $select);
            } catch (FieldNotSortableException|FieldNotFilterableException|FieldNotIndexedException $e) {
                // The field is being indexed again. Past entries shown for a while are better than an empty list.
                report($e);
            }
        }

        return $this->public->page($model, $public, $cursor, $size, select: $select);
    }

    /**
     * The start of today in the site's time zone, as the field's values are
     * stored. A date without a time is kept as midnight UTC of its day.
     */
    private function today(SchemaField $field): string
    {
        $today = CarbonImmutable::now($this->site->get()->timezone)->startOfDay();

        return ($field->settings['date_only'] ?? false)
            ? $today->format('Y-m-d').'T00:00:00Z'
            : $today->utc()->format('Y-m-d\TH:i:s\Z');
    }
}
