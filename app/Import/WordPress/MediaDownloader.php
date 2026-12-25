<?php

namespace App\Import\WordPress;

use App\Files\UploadLimits;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Fetches one file of the old site into a temporary file, with limits on
 * time and size.
 */
final class MediaDownloader
{
    private const MOST_REDIRECTS = 3;

    public function __construct(
        private readonly UrlGuard $guard,
        private readonly UploadLimits $limits,
    ) {}

    /**
     * @param  list<string>  $hosts
     * @return string The path of the downloaded file, which the caller removes.
     *
     * @throws MediaRefused
     */
    public function download(string $url, array $hosts): string
    {
        $target = $this->guard->check($url, $hosts);
        $first = $target['host'];
        $file = (string) tempnam(sys_get_temp_dir(), 'ss-wp-');
        $most = $this->limits->maxFileBytes();
        $kept = false;

        try {
            for ($hop = 0; $hop <= self::MOST_REDIRECTS; $hop++) {
                $response = Http::withoutRedirecting()
                    ->connectTimeout(5)
                    ->timeout(15)
                    ->withHeaders(['Accept-Encoding' => 'identity'])
                    ->withOptions([
                        'sink' => $file,
                        // A proxy would look the name up itself.
                        'proxy' => '',
                        'decode_content' => false,
                        'curl' => [CURLOPT_RESOLVE => [trim($target['host'], '[]').":{$target['port']}:{$target['ip']}"]],
                        'progress' => function ($total, $received) use ($most) {
                            if ($received > $most || $total > $most) {
                                throw new RuntimeException('too large');
                            }
                        },
                    ])
                    ->get($target['url']);

                if (in_array($response->status(), [301, 302, 303, 307, 308], true)) {
                    $target = $this->guard->check($this->resolve($target, $response->header('Location')), [$first]);

                    continue;
                }

                if ($response->status() !== 200) {
                    throw new MediaRefused("The old site answered {$response->status()}.");
                }

                clearstatcache(true, $file);

                if (filesize($file) > $most) {
                    throw new MediaRefused('The file is larger than an upload may be.');
                }

                $kept = true;

                return $file;
            }

            throw new MediaRefused('The address redirected too many times.');
        } catch (MediaRefused $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new MediaRefused(str_contains($e->getMessage(), 'too large')
                ? 'The file is larger than an upload may be.'
                : 'The file could not be downloaded in time from the old site.');
        } finally {
            if (! $kept) {
                @unlink($file);
            }
        }
    }

    /**
     * @param  array{scheme: string, host: string, port: int, url: string}  $from
     */
    private function resolve(array $from, string $location): string
    {
        $origin = "{$from['scheme']}://{$from['host']}";

        return match (true) {
            preg_match('/^https?:\/\//i', $location) === 1 => $location,
            str_starts_with($location, '//') => "{$from['scheme']}:{$location}",
            str_starts_with($location, '/') => $origin.$location,
            default => $origin.rtrim(dirname((string) parse_url($from['url'], PHP_URL_PATH)), '/\\').'/'.$location,
        };
    }
}
