<?php

declare(strict_types=1);

namespace App\Platform\Identity\Http;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** `POST /logout`: ends the staff web session. The browser stays known (KnownBrowsers) for the next sign-in. */
final class WebLogoutController
{
    public function __invoke(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/login');
    }
}
