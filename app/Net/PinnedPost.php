<?php

namespace App\Net;

use Illuminate\Support\Facades\Http;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;

/**
 * Sends a JSON body to an address somebody else chose and reads back the
 * status, nothing more. The address goes through UrlGuard, the connection is
 * made to the IP that was checked, and a redirect is never followed.
 */
final class PinnedPost
{
    /** As much of an answer as is read before the connection is dropped. */
    private const ANSWER_BYTES = 1024;

    public function __construct(private readonly UrlGuard $guard) {}

    /**
     * @param  array<string, string>  $headers
     * @param  int  $seconds  For the whole of it.
     * @return int The status of the answer.
     *
     * @throws FetchRefused when nothing was sent or nothing answered
     */
    public function send(string $url, string $body, array $headers, int $seconds = 5): int
    {
        // Without curl the request couldn't be held to the checked IP.
        if (! extension_loaded('curl')) {
            throw new FetchRefused('This host has no curl, which calling an address needs.');
        }

        $target = $this->guard->check($url);
        $status = null;

        try {
            return Http::withoutRedirecting()
                ->connectTimeout($seconds)
                ->timeout($seconds)
                ->withUserAgent('StarSystem')
                ->withHeaders([...$headers, 'Accept-Encoding' => 'identity'])
                ->withOptions([
                    // No "100 Continue" round trip, which would be read as the status. An empty
                    // Expect header would do it too, but Node answers 417 to one.
                    'expect' => false,
                    // A proxy would look the name up itself.
                    'proxy' => '',
                    'decode_content' => false,
                    'curl' => [CURLOPT_RESOLVE => [trim($target['host'], '[]').":{$target['port']}:{$target['ip']}"]],
                    'on_headers' => function (ResponseInterface $response) use (&$status) {
                        $status = $response->getStatusCode();
                    },
                    'progress' => function ($total, $received) {
                        if ($received > self::ANSWER_BYTES) {
                            throw new RuntimeException('read enough');
                        }
                    },
                ])
                ->withBody($body, 'application/json')
                ->post($target['url'])
                ->status();
        } catch (Throwable) {
            // A long answer is cut off on purpose, after its status came.
            return $status ?? throw new FetchRefused('The address could not be reached, or did not answer in time.');
        }
    }
}
