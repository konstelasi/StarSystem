<?php

namespace Tests\Feature;

use App\Http\Controllers\HomeController;
use App\Http\Middleware\ResolveSite;
use App\Models\Site;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class HomeStandInTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_site_without_pages_says_so_and_offers_the_way_in()
    {
        $site = Site::query()->findOrFail(config()->integer('starsystem.default_site'));
        $site->update(['name' => 'Rina & Sons']);

        // At an address of its own, because the public pages answer "/" here.
        $this->app->make(Router::class)->get('/stand-in', HomeController::class)->middleware(ResolveSite::class);

        $response = $this->get('/stand-in');

        $response->assertOk()
            ->assertSee('<h1>Rina &amp; Sons</h1>', false)
            ->assertSee('This site has no public pages.')
            ->assertSee('<a href="'.route('login').'">Sign in</a>', false)
            ->assertDontSee('data-page=', false)
            ->assertDontSee('<script', false);
        $this->assertStringStartsWith('text/html', (string) $response->headers->get('Content-Type'));
        $this->assertSame([], $response->headers->getCookies());
    }

    public function test_it_takes_the_home_address_only_when_nothing_else_has_it()
    {
        // As the app boots, the public pages have "/" and keep it.
        $this->get('/')->assertOk()->assertDontSee('This site has no public pages.');

        $router = new Router($this->app->make('events'), $this->app);
        $this->app->instance('router', $router);
        Route::swap($router);

        require base_path('routes/system.php');

        $this->assertSame(HomeController::class, $router->getRoutes()->get('GET')['/']->getActionName());
    }
}
