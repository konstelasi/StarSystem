<?php

namespace Tests\Feature\Import;

use App\Files\UploadLimits;
use App\Import\WordPress\MediaDownloader;
use App\Import\WordPress\MediaRefused;
use App\Net\FetchRefused;
use App\Net\PinnedDownload;
use App\Net\UrlGuard;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MediaDownloaderTest extends TestCase
{
    private function guard(): UrlGuard
    {
        return new UrlGuard(fn (string $host) => match ($host) {
            'old.example.com', 'other.example.com' => ['93.184.216.34'],
            'inside.example.com' => ['93.184.216.34', '10.0.0.5'],
            default => [],
        });
    }

    private function downloader(): MediaDownloader
    {
        return new MediaDownloader(new PinnedDownload($this->guard()), app(UploadLimits::class));
    }

    public function test_only_web_addresses_of_the_allowed_hosts_pass()
    {
        $allowed = ['old.example.com', 'inside.example.com', '127.0.0.1', '2130706433'];

        foreach ([
            'file:///etc/passwd', 'ftp://old.example.com/a.png', 'http://user:pw@old.example.com/a.png',
            'http://old.example.com:6379/', 'http://other.example.com/a.png', 'http://inside.example.com/a.png',
            'http://127.0.0.1/a.png', 'http://2130706433/a.png', 'http://old.example.com\@inside.example.com/',
        ] as $url) {
            try {
                $this->guard()->check($url, httpsOnly: false, hosts: $allowed);
                $this->fail("{$url} was allowed.");
            } catch (FetchRefused $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }

        $this->assertSame('93.184.216.34', $this->guard()->check('https://OLD.example.com/a.png', httpsOnly: false, hosts: $allowed)['ip']);
    }

    public function test_it_downloads_and_follows_a_redirect_only_on_the_same_host()
    {
        Http::fake([
            'http://old.example.com/a.png' => Http::response('', 301, ['Location' => 'https://old.example.com/a.png']),
            'https://old.example.com/a.png' => Http::response('picture'),
            'http://old.example.com/away.png' => Http::response('', 302, ['Location' => 'http://other.example.com/away.png']),
            '*' => Http::response('nothing', 404),
        ]);

        $file = $this->downloader()->download('http://old.example.com/a.png', ['old.example.com']);
        $this->assertSame('picture', file_get_contents($file));
        @unlink($file);

        $this->expectException(MediaRefused::class);
        $this->downloader()->download('http://old.example.com/away.png', ['old.example.com', 'other.example.com']);
    }
}
