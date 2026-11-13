<?php

declare(strict_types=1);

namespace Tests\Fixtures\Http;

use Illuminate\Http\Exceptions\HttpResponseException;

/** Middleware that answers with a ready-made 418, the way validation or auth middleware short-circuits. */
final class ThrowsReadyResponse
{
    public function handle(): never
    {
        throw new HttpResponseException(response('I am a teapot', 418, ['X-Probe' => 'kept']));
    }
}
