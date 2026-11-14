<?php

declare(strict_types=1);

namespace App\Platform\Owner\Http;

use App\Platform\Identity\Models\User;
use App\Platform\Tenancy\CurrentSchool;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use LogicException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * The `owner` middleware for the owner area (`/owner/...`, after `auth`): 403 unless the signed-in user is the
 * platform owner, read fresh on every request. It is Livewire persistent middleware too (AppServiceProvider), so
 * every update of an owner screen asks again. The owner area has no tenancy: no school is ever current in it, and
 * it refuses to run if one is.
 */
final readonly class EnsurePlatformOwner
{
    /** The ability the owner screens' row actions and forms name; answered by isOwner(), not by a school role. */
    public const string ABILITY = 'platform.owner';

    public function __construct(private CurrentSchool $current) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! self::isOwner()) {
            throw new AccessDeniedHttpException;
        }

        if ($this->current->get() !== null) {
            throw new LogicException('The owner area runs with no school set.');
        }

        $response = $next($request);

        return $response instanceof Response ? $response : throw new LogicException('Expected a response.');
    }

    /** Whether the signed-in user is the platform owner. */
    public static function isOwner(): bool
    {
        $user = Auth::guard('web')->user();

        return $user instanceof User && $user->is_platform_owner;
    }

    /** For the owner Actions: refuse anyone but the signed-in platform owner. */
    public static function authorize(): void
    {
        if (! self::isOwner()) {
            throw new AuthorizationException;
        }
    }
}
