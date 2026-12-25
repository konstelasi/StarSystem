<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A post or a file read out of an export. It is reached through its import,
 * which is what keeps it to one site.
 *
 * @property int $id
 * @property int $import_id
 * @property int $position
 * @property string $kind
 * @property string $post_type
 * @property int $wp_id
 * @property array<string, mixed> $payload
 * @property string $state
 * @property int $attempts
 * @property list<string>|null $notes
 */
class WordPressImportRow extends Model
{
    public const POST = 'post';

    public const MEDIA = 'media';

    public const WAITING = 'waiting';

    public const DONE = 'done';

    public const SKIPPED = 'skipped';

    public const FAILED = 'failed';

    /** Left out because the person didn't choose it. */
    public const IGNORED = 'ignored';

    public $timestamps = false;

    protected $table = 'ss_wp_import_rows';

    protected $fillable = [
        'import_id',
        'position',
        'kind',
        'post_type',
        'wp_id',
        'payload',
        'state',
        'attempts',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'wp_id' => 'integer',
            'position' => 'integer',
            'payload' => 'array',
            'attempts' => 'integer',
            'notes' => 'array',
        ];
    }
}
