<?php

declare(strict_types=1);

namespace App\Platform\Identity\Http;

use App\Platform\Identity\LocalSignIn;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** `GET /dev/sign-in` (local only, signed): opens a dev:sign-in-link link. 404 outside local, 403 for a spent link. */
final class LocalSignInController
{
    public function __invoke(Request $request, LocalSignIn $local): RedirectResponse
    {
        abort_unless($local->allowed(), 404);

        $to = $local->open($request);
        abort_if($to === null, 403);

        return redirect()->to($to);
    }
}
