<?php

namespace App\Api\Http;

use App\Api\Content\Moment;
use App\Api\Refusal;
use App\Models\SchemaModel;
use App\Preview\PreviewPasses;
use Illuminate\Http\Request;

/**
 * Trades a preview code for a preview token. The code is the only proof asked
 * for, so this takes no key.
 */
final class PreviewController
{
    public function __construct(
        private readonly ApiBody $body,
        private readonly PreviewPasses $passes,
    ) {}

    public function __invoke(Request $request): ApiAnswer
    {
        $this->body->query($request);
        $code = $this->body->json($request, ['preview_code'])['preview_code'] ?? null;

        if (! is_string($code)) {
            throw Refusal::validation([['pointer' => '/body/preview_code', 'message' => 'Send the preview code as text.']]);
        }

        $pass = $this->passes->trade($code);

        return new ApiAnswer(['data' => [
            'token' => $pass['token'],
            'expires_at' => Moment::write($pass['expires_at']),
            'model' => SchemaModel::query()->whereKey($pass['entry']->modelId)->value('slug'),
            'id' => $pass['entry']->entryId,
        ]]);
    }
}
