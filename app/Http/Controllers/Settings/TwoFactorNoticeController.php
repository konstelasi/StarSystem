<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Closes the notice that says the install owner turned two-factor off.
 */
class TwoFactorNoticeController extends Controller
{
    public function __invoke(Request $request): RedirectResponse
    {
        $request->user()->forceFill(['two_factor_removed_at' => null])->save();

        return back();
    }
}
