<?php

namespace App\Models;

use App\Sites\BelongsToSite;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One run over one WordPress export file.
 *
 * @property int $id
 * @property int $tenant_id
 * @property int|null $created_by
 * @property string $status
 * @property string $file_name
 * @property string|null $path
 * @property bool $uploaded
 * @property string $source
 * @property int $scanned
 * @property array<string, mixed>|null $summary
 * @property array<string, mixed>|null $options
 * @property string|null $error
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class WordPressImport extends Model
{
    use BelongsToSite;

    public const SCANNING = 'scanning';

    public const READY = 'ready';

    public const IMPORTING = 'importing';

    public const DONE = 'done';

    public const UNDOING = 'undoing';

    public const UNDONE = 'undone';

    public const FAILED = 'failed';

    /** The statuses that still have work waiting. */
    public const ACTIVE = [self::SCANNING, self::IMPORTING, self::UNDOING];

    protected $table = 'ss_wp_imports';

    protected $fillable = [
        'created_by',
        'status',
        'file_name',
        'path',
        'uploaded',
        'source',
        'scanned',
        'summary',
        'options',
        'error',
    ];

    protected $attributes = [
        'scanned' => 0,
        'source' => '',
        'uploaded' => false,
    ];

    protected function casts(): array
    {
        return [
            'uploaded' => 'boolean',
            'scanned' => 'integer',
            'summary' => 'array',
            'options' => 'array',
        ];
    }

    /**
     * @return HasMany<WordPressImportRow, $this>
     */
    public function rows(): HasMany
    {
        return $this->hasMany(WordPressImportRow::class, 'import_id');
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE, true);
    }
}
