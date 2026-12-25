<?php

namespace App\Http\Controllers;

use App\Sites\CurrentSite;
use Illuminate\Contracts\View\View;

/**
 * What `/` answers on a site that shows no pages of its own, so a visitor
 * learns the address is right and a member finds the way in.
 */
class HomeController extends Controller
{
    public function __invoke(CurrentSite $site): View
    {
        return view('home', ['name' => $site->get()->name]);
    }
}
