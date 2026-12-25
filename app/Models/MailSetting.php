<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;

/**
 * The install's mail server as typed on the Mail page. It belongs to no
 * site, so it has no tenant.
 *
 * @property int $id
 * @property string $host
 * @property int $port
 * @property string $security
 * @property string|null $username
 * @property string|null $password
 * @property string $from_address
 * @property string $from_name
 */
#[Fillable(['host', 'port', 'security', 'username', 'password', 'from_address', 'from_name'])]
#[Hidden(['password'])]
class MailSetting extends Model
{
    /** Plain connection, no encryption. */
    public const SECURITY_NONE = 'none';

    /** Starts plain and must switch to encryption (STARTTLS). */
    public const SECURITY_STARTTLS = 'tls';

    /** Encrypted from the first byte. */
    public const SECURITY_TLS = 'ssl';

    protected $table = 'ss_mail_settings';

    protected function casts(): array
    {
        return [
            'port' => 'integer',
            'password' => 'encrypted',
        ];
    }
}
