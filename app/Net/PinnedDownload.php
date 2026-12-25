<?php

namespace App\Net;

use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Fetches one address somebody else chose into a temporary file. Every
 * address on the way, redirects included, goes through UrlGuard, and the
 * connection is made to the IP that was checked.
 *
 * Nothing about the site or the person is sent along.
 */
final class PinnedDownload
{
    public function __construct(private readonly UrlGuard $guard) {}

    /**
     * @param  int  $mostBytes  A longer answer is given up on.
     * @param  int  $seconds  For the whole of it, redirects included.
     * @param  int  $redirects  How many to follow.
     * @param  list<string>|null  $hosts  The only hosts that may be asked, in lowercase. Any public one when null.
     * @param  bool  $sameHost  Whether a redirect has to stay on the host first asked.
     * @return string The path of the file, which the caller removes.
     *
     * @throws FetchRefused
     */
    public function toFile(string $url, int $mostBytes, int $seconds = 15, int $redirects = 3, bool $httpsOnly = true, ?array $hosts = null, bool $sameHost = false): string
    {
        // Without curl the request would go through PHP's own stream wrapper,
        // which looks the name up again and can't be held to an IP.
        if (! extension_loaded('curl')) {
            throw new FetchRefused('This host has no curl, which fetching an address needs.');
        }

        $until = microtime(true) + $seconds;
        $target = $this->guard->check($url, $httpsOnly, $hosts);
        $onward = $sameHost ? [$target['host']] : $hosts;
        $file = (string) tempnam(sys_get_temp_dir(), 'ss-fetch-');
        $kept = false;

        try {
            for ($hop = 0; $hop <= $redirects; $hop++) {
                $left = $until - microtime(true);

                if ($left <= 0) {
                    throw new FetchRefused('The address did not answer in time.');
                }

                $response = Http::withoutRedirecting()
                    ->connectTimeout((int) ceil(min(5, $left)))
                    ->timeout((int) ceil($left))
                    ->withUserAgent('StarSystem')
                    ->withHeaders(['Accept-Encoding' => 'identity'])
                    ->withOptions([
                        'sink' => $file,
                        // A proxy would look the name up itself.
                        'proxy' => '',
                        'decode_content' => false,
                        'curl' => [CURLOPT_RESOLVE => [trim($target['host'], '[]').":{$target['port']}:{$target['ip']}"]],
                        'progress' => function ($total, $received) use ($mostBytes) {
                            if ($received > $mostBytes || $total > $mostBytes) {
                                throw new RuntimeException('too large');
                            }
                        },
                    ])
                    ->get($target['url']);

                if (in_array($response->status(), [301, 302, 303, 307, 308], true) && $response->header('Location') !== '') {
                    $target = $this->guard->check($this->resolve($target, $response->header('Location')), $httpsOnly, $onward);

                    continue;
                }

                if ($response->status() !== 200) {
                    throw new FetchRefused("The address answered {$response->status()}.");
                }

                clearstatcache(true, $file);

                if (filesize($file) > $mostBytes) {
                    throw new FetchRefused($this->tooLarge($mostBytes));
                }

                $kept = true;

                return $file;
            }

            throw new FetchRefused($redirects === 0 ? 'The address leads to another one.' : 'The address redirected too many times.');
        } catch (FetchRefused $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new FetchRefused(str_contains($e->getMessage(), 'too large') ? $this->tooLarge($mostBytes) : 'The address could not be read in time.');
        } finally {
            if (! $kept) {
                @unlink($file);
            }
        }
    }

    /**
     * The same for a short text, with no file left behind.
     *
     * @throws FetchRefused
     */
    public function text(string $url, int $mostBytes, int $seconds = 5, int $redirects = 0): string
    {
        $file = $this->toFile($url, $mostBytes, $seconds, $redirects);

        try {
            return (string) file_get_contents($file);
        } finally {
            @unlink($file);
        }
    }

    private function tooLarge(int $mostBytes): string
    {
        return $mostBytes < 1024 * 1024
            ? 'The answer is larger than '.intdiv($mostBytes, 1024).' KB.'
            : 'The file is larger than '.intdiv($mostBytes, 1024 * 1024).' MB.';
    }

    /**
     * @param  array{scheme: string, host: string, port: int, url: string}  $from
     */
    private function resolve(array $from, string $location): string
    {
        $origin = "{$from['scheme']}://{$from['host']}";

        return match (true) {
            preg_match('/^[a-z][a-z0-9+.-]*:/i', $location) === 1 => $location,
            str_starts_with($location, '//') => "{$from['scheme']}:{$location}",
            str_starts_with($location, '/') => $origin.$location,
            default => $origin.rtrim(dirname((string) parse_url($from['url'], PHP_URL_PATH)), '/\\').'/'.$location,
        };
    }
}
