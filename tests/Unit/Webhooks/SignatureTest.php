<?php

namespace Tests\Unit\Webhooks;

use App\Webhooks\Signature;
use PHPUnit\Framework\TestCase;

class SignatureTest extends TestCase
{
    public function test_the_code_covers_the_time_and_the_body(): void
    {
        $code = hash_hmac('sha256', '1798192800.{"a":1}', 'whsec_test');

        $this->assertSame("t=1798192800,v1={$code}", Signature::header('{"a":1}', 'whsec_test', 1798192800));
        $this->assertNotSame(Signature::header('{"a":1}', 'whsec_test', 1798192800), Signature::header('{"a":1}', 'whsec_test', 1798192801));
    }
}
