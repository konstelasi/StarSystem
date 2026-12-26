<?php

namespace Tests\Feature\Security;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Symfony\Component\Mime\Address;
use Tests\TestCase;
use Throwable;

class LoggedErrorsTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_failed_query_keeps_its_values_out_of_its_message()
    {
        try {
            DB::table('users')->insert(['no_such_column' => 'Budi Santoso']);
            $this->fail('The query should have failed.');
        } catch (QueryException $e) {
            $this->assertStringNotContainsString('Budi', $e->getMessage());
            $this->assertStringContainsString('no_such_column', $e->getMessage());
        }
    }

    public function test_a_stack_trace_leaves_out_what_each_call_was_given()
    {
        $thrown = (fn (string $name) => new RuntimeException('It failed.'))('Budi Santoso');

        $this->assertStringNotContainsString('Budi', $thrown->getTraceAsString());
    }

    public function test_an_address_the_mailer_refuses_is_not_logged()
    {
        $logged = [];
        Log::listen(function (MessageLogged $event) use (&$logged): void {
            $logged[] = $event->message;
        });

        // The contact form takes this one, and the mailer does not.
        try {
            new Address('(x)budi@example.com');
            $this->fail('The address should have been refused.');
        } catch (Throwable $e) {
            report($e);
        }

        $this->assertCount(1, $logged);
        $this->assertStringNotContainsString('budi', $logged[0]);
    }
}
