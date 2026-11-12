<?php

declare(strict_types=1);

namespace App\Platform\Http;

use Closure;
use Illuminate\Http\Request;
use LogicException;
use Symfony\Component\HttpFoundation\Response;

/**
 * On every /api route: an app older than config('mobile.min_version') gets 426 app.upgrade_required with
 * `min_version`, so it asks the user to update instead of misbehaving. No header is allowed (web tools,
 * curl). A header that is not semver is a client bug, not an old app: 422 validation.failed on
 * `X-App-Version` (426 would send the user to a store update that may not fix it).
 */
final class RequireAppVersion
{
    public const string HEADER = 'X-App-Version';

    public function handle(Request $request, Closure $next): Response
    {
        $sent = $request->headers->get(self::HEADER);

        if ($sent !== null) {
            $version = SemVer::parse($sent)
                ?? throw new Problem(422, ProblemCodes::VALIDATION_FAILED, [self::HEADER => [__('app.version_malformed')]]);

            $min = config('mobile.min_version');
            $minimum = is_string($min) ? SemVer::parse($min) : null;

            if ($minimum === null) {
                throw new LogicException('mobile.min_version must be a semantic version.');
            }

            if ($version->compare($minimum) < 0) {
                throw new Problem(426, ProblemCodes::APP_UPGRADE_REQUIRED, extra: ['min_version' => $min]);
            }
        }

        $response = $next($request);

        return $response instanceof Response ? $response : throw new LogicException('Expected an HTTP response.');
    }
}
