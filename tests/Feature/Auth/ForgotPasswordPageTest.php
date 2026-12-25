<?php

namespace Tests\Feature\Auth;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Features;
use Tests\TestCase;

class ForgotPasswordPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_page_is_told_whether_a_link_can_be_emailed(): void
    {
        $this->skipUnlessFortifyHas(Features::resetPasswords());

        foreach (['log' => false, 'smtp' => true] as $mailer => $ready) {
            config(['mail.default' => $mailer]);

            $this->get(route('password.request'))->assertInertia(fn (Assert $page) => $page
                ->component('auth/ForgotPassword')
                ->where('mailReady', $ready));
        }
    }
}
