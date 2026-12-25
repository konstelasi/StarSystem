<?php

namespace Modules\Frontend\Contact;

use App\Sites\BelongsToSite;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * What a visitor wrote in the contact form. It is a record of its own and never
 * an entry, so it is never published and never given to a key or an AI app.
 *
 * @property int $id
 * @property int $tenant_id
 * @property string $name
 * @property string $email
 * @property string|null $phone
 * @property string $message
 * @property string $page
 * @property bool $suspicious
 * @property bool $mail_failed
 * @property CarbonImmutable|null $read_at
 * @property CarbonImmutable $created_at
 */
final class VisitorMessage extends Model
{
    use BelongsToSite;

    public const UPDATED_AT = null;

    protected $table = 'ss_visitor_messages';

    protected $fillable = ['name', 'email', 'phone', 'message', 'page', 'suspicious', 'mail_failed', 'read_at'];

    protected $attributes = ['suspicious' => false, 'mail_failed' => false];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['suspicious' => 'boolean', 'mail_failed' => 'boolean', 'read_at' => 'datetime', 'created_at' => 'datetime'];
    }
}
