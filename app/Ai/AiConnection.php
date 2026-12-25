<?php

namespace App\Ai;

use App\Sites\BelongsToSite;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

/**
 * The provider a site's owner connected, with their own key, or with none
 * when it is a server of their own that asks for none. A site without a row
 * has no AI help.
 *
 * The key is stored encrypted and hidden from every array and JSON form of
 * the model, so it can't reach a page by accident.
 *
 * @property int $id
 * @property int $tenant_id
 * @property string $provider
 * @property string|null $address
 * @property string|null $api_key
 * @property string $model
 * @property int $monthly_limit
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class AiConnection extends Model
{
    use BelongsToSite;

    public const ANTHROPIC = 'anthropic';

    public const OPENAI_COMPATIBLE = 'openai_compatible';

    public const PROVIDERS = [self::ANTHROPIC, self::OPENAI_COMPATIBLE];

    protected $table = 'ss_ai_connections';

    protected $fillable = ['provider', 'address', 'api_key', 'model', 'monthly_limit'];

    protected $hidden = ['api_key'];

    protected function casts(): array
    {
        return [
            'api_key' => 'encrypted',
            'monthly_limit' => 'integer',
        ];
    }

    /**
     * @throws AiException when the key was encrypted with another APP_KEY,
     *                     as after a site is moved without its .env
     */
    public function key(): ?string
    {
        // Decrypted here and not through the cast, so that the failure is in sight.
        $stored = $this->attributes['api_key'] ?? null;

        try {
            return $stored === null ? null : Crypt::decryptString($stored);
        } catch (DecryptException) {
            throw AiException::because('The saved provider key can\'t be read any more. Ask whoever looks after AI help to enter it again.');
        }
    }

    /**
     * The name of the service that answers, for the page and the messages.
     */
    public function providerName(): string
    {
        return $this->provider === self::ANTHROPIC ? 'Anthropic' : (string) parse_url((string) $this->address, PHP_URL_HOST);
    }
}
