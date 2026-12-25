<?php

namespace Tests\Feature\Net;

use App\Net\FetchRefused;
use App\Net\PinnedDownload;
use App\Net\UrlGuard;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PinnedDownloadTest extends TestCase
{
    private function guard(): UrlGuard
    {
        return new UrlGuard(fn (string $host) => match ($host) {
            'files.example.com', 'other.example.com' => ['93.184.216.34'],
            'inside.example.com' => ['93.184.216.34', '10.0.0.5'],
            'localhost' => ['127.0.0.1'],
            default => [],
        });
    }

    private function download(): PinnedDownload
    {
        return new PinnedDownload($this->guard());
    }

    public function test_private_and_local_addresses_are_never_public()
    {
        foreach (['127.0.0.1', '10.1.2.3', '172.16.0.1', '192.168.1.1', '169.254.169.254', '100.64.0.1', '0.0.0.0', '224.0.0.1', '::1', 'fe80::1', 'fd00::1', '::ffff:127.0.0.1', '64:ff9b::7f00:1', '2002:7f00:1::'] as $ip) {
            $this->assertFalse(UrlGuard::isPublic($ip), $ip);
        }

        $this->assertTrue(UrlGuard::isPublic('93.184.216.34'));
        $this->assertTrue(UrlGuard::isPublic('2606:4700:4700::1111'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function refused(): array
    {
        return [
            'a file' => ['file:///etc/passwd'],
            'no encryption' => ['http://files.example.com/a.png'],
            'a password' => ['https://user:pw@files.example.com/a.png'],
            'another port' => ['https://files.example.com:6379/'],
            'the plain web port' => ['https://files.example.com:80/'],
            'one private answer among public ones' => ['https://inside.example.com/a.png'],
            'this computer by name' => ['https://localhost/a.png'],
            'this computer by number' => ['https://127.0.0.1/a.png'],
            'this computer in IPv6' => ['https://[::1]/a.png'],
            'a number for a host' => ['https://2130706433/a.png'],
            'a name nobody knows' => ['https://nowhere.example.com/a.png'],
            'a backslash' => ['https://files.example.com\@inside.example.com/'],
            'a line break' => ["https://files.example.com/a\r\nHost: inside"],
            'no address at all' => ['a.png'],
        ];
    }

    #[DataProvider('refused')]
    public function test_these_addresses_are_never_requested(string $url)
    {
        Http::fake();

        try {
            $this->download()->toFile($url, 1000);
            $this->fail("{$url} was allowed.");
        } catch (FetchRefused $e) {
            $this->assertNotSame('', $e->getMessage());
        }

        Http::assertNothingSent();
    }

    public function test_plain_http_and_a_list_of_hosts_can_be_asked_for()
    {
        $this->assertSame('93.184.216.34', $this->guard()->check('http://FILES.example.com/a.png', httpsOnly: false, hosts: ['files.example.com'])['ip']);

        $this->expectException(FetchRefused::class);
        $this->guard()->check('http://other.example.com/a.png', httpsOnly: false, hosts: ['files.example.com']);
    }

    public function test_it_connects_to_the_checked_ip_and_says_nothing_about_the_site()
    {
        $options = [];
        Http::fake(function (Request $request, array $sent) use (&$options) {
            $options = $sent;

            return Http::response('picture');
        });

        $file = $this->download()->toFile('https://files.example.com/a.png', 1000);

        $this->assertSame('picture', file_get_contents($file));
        $this->assertSame(['files.example.com:443:93.184.216.34'], $options['curl'][CURLOPT_RESOLVE]);
        $this->assertSame('', $options['proxy']);
        Http::assertSent(fn (Request $request) => ! $request->hasHeader('Cookie') && ! $request->hasHeader('Referer') && ! $request->hasHeader('Authorization'));
        @unlink($file);
    }

    public function test_every_redirect_is_checked_again()
    {
        Http::fake([
            'https://files.example.com/moved.png' => Http::response('', 301, ['Location' => 'https://other.example.com/a.png']),
            'https://other.example.com/a.png' => Http::response('picture'),
            'https://files.example.com/inside.png' => Http::response('', 302, ['Location' => 'https://inside.example.com/a.png']),
            'https://files.example.com/plain.png' => Http::response('', 302, ['Location' => 'http://other.example.com/a.png']),
            'https://files.example.com/file.png' => Http::response('', 302, ['Location' => 'file:///etc/passwd']),
            'https://files.example.com/round.png' => Http::response('', 302, ['Location' => '/round.png']),
        ]);

        $this->assertSame('picture', $this->download()->text('https://files.example.com/moved.png', 1000, redirects: 1));

        foreach (['inside', 'plain', 'file', 'round'] as $name) {
            try {
                $this->download()->toFile("https://files.example.com/{$name}.png", 1000);
                $this->fail("{$name} was followed.");
            } catch (FetchRefused) {
                $this->addToAssertionCount(1);
            }
        }

        $this->expectException(FetchRefused::class);
        $this->download()->text('https://files.example.com/moved.png', 1000);
    }

    public function test_a_long_answer_and_an_error_are_refused()
    {
        Http::fake([
            'https://files.example.com/long' => Http::response(str_repeat('a', 2001)),
            '*' => Http::response('gone', 404),
        ]);

        foreach (['https://files.example.com/long' => '1 KB', 'https://files.example.com/gone' => '404'] as $url => $says) {
            try {
                $this->download()->text($url, 1024);
                $this->fail("{$url} was accepted.");
            } catch (FetchRefused $e) {
                $this->assertStringContainsString($says, $e->getMessage());
            }
        }
    }
}
