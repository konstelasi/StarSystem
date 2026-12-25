<?php

namespace Modules\Frontend;

/**
 * One row of the address table: where the site shows a public model. Which
 * of the model's entries are public is PublicAccess's to say.
 *
 * The row names the model and its fields by id, not by name, so renaming
 * a field or a model leaves the address working. $path is one segment such
 * as "blog", or empty for the root address. The model at the root address
 * may also say which entry is the home page, by its slug.
 */
final class FrontendRoute
{
    /**
     * @param  int  $modelId  The ss_models id.
     * @param  string  $slugField  The uuid of the text field that holds an entry's address.
     * @param  string  $titleField  The uuid of the field that names an entry.
     * @param  bool  $list  Whether the address itself lists the model's entries.
     * @param  string|null  $descriptionField  The uuid of the field that describes an entry to search engines and in shared links. Null takes the start of its text.
     * @param  string|null  $imageField  The uuid of the file field that holds its picture there. Null takes the first picture it has.
     * @param  string|null  $menuField  The uuid of the checkbox that puts a page at the root address in the menu. Null puts none there.
     * @param  string|null  $orderField  The uuid of the date, number or text field its list is put in order by. Null is newest first.
     * @param  bool  $orderDown  Whether that order runs from the highest value down.
     * @param  bool  $hidePast  Whether the list leaves out what is over, going by the date in the order field.
     */
    public function __construct(
        public readonly int $modelId,
        public readonly string $path,
        public readonly string $slugField,
        public readonly string $titleField,
        public readonly bool $list,
        public readonly ?string $homeSlug,
        public readonly string $label,
        public readonly ?string $descriptionField = null,
        public readonly ?string $imageField = null,
        public readonly ?string $menuField = null,
        public readonly ?string $orderField = null,
        public readonly bool $orderDown = false,
        public readonly bool $hidePast = false,
    ) {}

    /**
     * Reads a row as it is stored or submitted. Anything missing or of the
     * wrong kind becomes empty, which the settings check then reports.
     *
     * @param  array<array-key, mixed>  $row
     */
    public static function fromArray(array $row): self
    {
        $text = fn (string $key): string => is_string($row[$key] ?? null) ? trim($row[$key]) : '';
        $optional = fn (string $key): ?string => $text($key) === '' ? null : $text($key);

        return new self(
            modelId: is_int($row['model_id'] ?? null) || (is_string($row['model_id'] ?? null) && ctype_digit($row['model_id'])) ? (int) $row['model_id'] : 0,
            path: trim($text('path'), '/'),
            slugField: $text('slug_field'),
            titleField: $text('title_field'),
            list: filter_var($row['list'] ?? false, FILTER_VALIDATE_BOOL),
            homeSlug: $optional('home_slug'),
            label: $text('label'),
            descriptionField: $optional('description_field'),
            imageField: $optional('image_field'),
            menuField: $optional('menu_field'),
            orderField: $optional('order_field'),
            orderDown: filter_var($row['order_down'] ?? false, FILTER_VALIDATE_BOOL),
            hidePast: filter_var($row['hide_past'] ?? false, FILTER_VALIDATE_BOOL),
        );
    }

    /**
     * @return array{model_id: int, path: string, slug_field: string, title_field: string, list: bool, home_slug: string|null, label: string, description_field: string|null, image_field: string|null, menu_field: string|null, order_field: string|null, order_down: bool, hide_past: bool}
     */
    public function toArray(): array
    {
        return [
            'model_id' => $this->modelId,
            'path' => $this->path,
            'slug_field' => $this->slugField,
            'title_field' => $this->titleField,
            'list' => $this->list,
            'home_slug' => $this->homeSlug,
            'label' => $this->label,
            'description_field' => $this->descriptionField,
            'image_field' => $this->imageField,
            'menu_field' => $this->menuField,
            'order_field' => $this->orderField,
            'order_down' => $this->orderDown,
            'hide_past' => $this->hidePast,
        ];
    }

    /**
     * The same row with other choices where they may be left empty.
     */
    public function withOptionalFields(?string $descriptionField, ?string $imageField, ?string $menuField, ?string $orderField, bool $orderDown, bool $hidePast): self
    {
        return new self($this->modelId, $this->path, $this->slugField, $this->titleField, $this->list, $this->homeSlug, $this->label, $descriptionField, $imageField, $menuField, $orderField, $orderDown, $hidePast);
    }

    public function isRoot(): bool
    {
        return $this->path === '';
    }
}
