<?php

namespace App\Import\WordPress;

use App\Files\UploadLimits;
use App\Net\FetchRefused;
use App\Net\PinnedDownload;

/**
 * Fetches one file of the old site into a temporary file, no larger than an
 * upload may be.
 */
final class MediaDownloader
{
    public function __construct(
        private readonly PinnedDownload $download,
        private readonly UploadLimits $limits,
    ) {}

    /**
     * The address comes from an uploaded export, so only the ticked hosts are
     * asked, and a redirect may not leave the one it started on.
     *
     * @param  list<string>  $hosts  In lowercase.
     * @return string The path of the downloaded file, which the caller removes.
     *
     * @throws MediaRefused
     */
    public function download(string $url, array $hosts): string
    {
        try {
            return $this->download->toFile($url, $this->limits->maxFileBytes(), httpsOnly: false, hosts: $hosts, sameHost: true);
        } catch (FetchRefused $e) {
            throw new MediaRefused($e->getMessage());
        }
    }
}
