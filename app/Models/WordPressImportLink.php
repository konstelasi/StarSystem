<?php

namespace App\Models;

use App\Sites\BelongsToSite;
use Illuminate\Database\Eloquent\Model;

/**
 * What one WordPress id became on this site: an entry or a file.
 *
 * @property int $id
 * @property int $tenant_id
 * @property int|null $import_id
 * @property string $source
 * @property string $kind
 * @property int $wp_id
 * @property int|null $model_id
 * @property int|null $entry_id
 * @property int|null $file_id
 * @property string|null $slug
 * @property string|null $url_hash
 */
class WordPressImportLink extends Model
{
    use BelongsToSite;

    public const ENTRY = 'entry';

    public const MEDIA = 'media';

    protected $table = 'ss_wp_import_links';

    protected $fillable = [
        'import_id',
        'source',
        'kind',
        'wp_id',
        'model_id',
        'entry_id',
        'file_id',
        'slug',
        'url_hash',
    ];

    protected function casts(): array
    {
        return [
            'wp_id' => 'integer',
            'model_id' => 'integer',
            'entry_id' => 'integer',
            'file_id' => 'integer',
        ];
    }
}
