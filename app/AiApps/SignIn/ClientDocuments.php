<?php

namespace App\AiApps\SignIn;

use App\Net\FetchRefused;
use App\Net\PinnedDownload;
use Illuminate\Support\Facades\Cache;

/**
 * Reads the document an app names itself with. Only ask for one once the
 * person is known to be allowed to connect apps, so that a stranger can't
 * make the site send requests.
 */
final class ClientDocuments
{
    private const MOST_BYTES = 20 * 1024;

    private const SECONDS = 5;

    private const KEEP_FOR = 3600;

    public function __construct(private readonly PinnedDownload $download) {}

    /**
     * @throws ConnectRefused
     */
    public function get(string $clientId): ClientDocument
    {
        if (! ClientDocument::isClientId($clientId)) {
            throw new ConnectRefused('This app doesn\'t name itself with an https address, which it has to do to sign in.');
        }

        $key = 'ai-app-document:'.hash('sha256', $clientId);
        $kept = Cache::get($key);

        if (is_string($kept)) {
            return ClientDocument::read($clientId, $kept);
        }

        try {
            $json = $this->download->text($clientId, self::MOST_BYTES, self::SECONDS);
        } catch (FetchRefused $e) {
            throw new ConnectRefused('The document this app uses to say who it is could not be read. '.$e->getMessage());
        }

        $document = ClientDocument::read($clientId, $json);
        Cache::put($key, $json, self::KEEP_FOR);

        return $document;
    }
}
