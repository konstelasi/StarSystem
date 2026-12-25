<?php

namespace Tests\Feature\Ai;

use App\Ai\AddressGuard;
use App\Ai\AiException;
use App\Net\UrlGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AddressGuardTest extends TestCase
{
    /**
     * @param  list<string>  $ips
     */
    private function guard(array $ips): AddressGuard
    {
        return new AddressGuard(fn () => $ips);
    }

    public function test_a_public_address_is_allowed_and_the_request_is_tied_to_what_was_checked()
    {
        $options = $this->guard(['93.184.215.14'])->check('https://models.example.com:8443/v1');

        $this->assertFalse($options['allow_redirects']);
        $this->assertSame(['models.example.com:8443:93.184.215.14'], $options['curl'][CURLOPT_RESOLVE]);
    }

    public function test_an_ipv6_only_host_is_tied_with_brackets()
    {
        $options = $this->guard(['2606:4700:4700::1111'])->check('https://models.example.com/v1');

        $this->assertSame(['models.example.com:443:[2606:4700:4700::1111]'], $options['curl'][CURLOPT_RESOLVE]);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function privateAddresses(): array
    {
        return [
            'loopback' => ['127.0.0.1'],
            'private 10' => ['10.0.0.5'],
            'private 172' => ['172.16.4.4'],
            'private 192' => ['192.168.1.10'],
            'cloud metadata' => ['169.254.169.254'],
            'carrier network' => ['100.64.0.1'],
            'any' => ['0.0.0.0'],
            'multicast' => ['224.0.0.1'],
            'ipv6 loopback' => ['::1'],
            'ipv6 unique local' => ['fd00::1'],
            'ipv6 link local' => ['fe80::1'],
            'ipv4 inside ipv6' => ['::ffff:10.0.0.5'],
            'nat64' => ['64:ff9b::a00:5'],
            '6to4' => ['2002:a00:5::1'],
            'not an address' => ['nonsense'],
        ];
    }

    #[DataProvider('privateAddresses')]
    public function test_a_private_address_is_refused_even_beside_a_public_one(string $ip)
    {
        $this->assertFalse(UrlGuard::isPublic($ip));

        $this->expectException(AiException::class);
        $this->guard(['93.184.215.14', $ip])->check('https://models.example.com/v1');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function badAddresses(): array
    {
        return [
            'no scheme' => ['models.example.com/v1'],
            'not encrypted' => ['http://models.example.com/v1'],
            'another scheme' => ['file:///etc/passwd'],
            'a user name' => ['https://user@models.example.com/v1'],
            'a query' => ['https://models.example.com/v1?a=1'],
            'an address in numbers' => ['https://192.168.1.10/v1'],
            'an ipv6 loopback' => ['https://[::1]/v1'],
        ];
    }

    #[DataProvider('badAddresses')]
    public function test_an_unsuitable_address_is_refused(string $address)
    {
        $this->expectException(AiException::class);
        $this->guard(['93.184.215.14'])->check($address);
    }

    public function test_a_name_that_resolves_to_nothing_is_refused()
    {
        $this->expectExceptionMessage('can\'t be found');
        $this->guard([])->check('https://models.example.com/v1');
    }

    public function test_the_server_setting_allows_a_private_address_and_still_no_redirect()
    {
        config(['starsystem.ai.allow_private_addresses' => true]);

        $this->assertSame(['allow_redirects' => false], $this->guard(['127.0.0.1'])->check('http://localhost:11434/v1'));
    }

    public function test_the_chat_path_and_a_trailing_slash_are_taken_off()
    {
        $this->assertSame('https://models.example.com/v1', AddressGuard::normalize(' https://models.example.com/v1/chat/completions/ '));
        $this->assertSame('https://models.example.com/v1', AddressGuard::normalize('https://models.example.com/v1/'));
    }
}
