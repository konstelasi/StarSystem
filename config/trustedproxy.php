<?php

/*
|--------------------------------------------------------------------------
| Trusted proxies
|--------------------------------------------------------------------------
|
| The proxies in front of this install, such as a CDN or a load balancer, by
| address or range. Only from these is the visitor's address believed. The
| host and the scheme are never taken from them (see bootstrap/app.php).
|
| With none named, the list is empty rather than null. Laravel would otherwise
| trust every caller on some hosting platforms' domain names, which anybody can
| put in a Host header.
|
*/

return [

    'proxies' => array_values(array_filter(
        array_map('trim', explode(',', (string) env('TRUSTED_PROXIES', ''))),
        // Addresses and ranges only, so no word such as "*" trusts everyone.
        fn (string $proxy): bool => preg_match('~^([^/]+)(/\d{1,3})?$~', $proxy, $parts) === 1
            && filter_var($parts[1], FILTER_VALIDATE_IP) !== false,
    )),

];
