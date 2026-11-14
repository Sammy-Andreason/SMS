<?php

declare(strict_types=1);

namespace App\Platform\Support\Actions;

use App\Platform\Authorization\AccessContext;
use App\Platform\Http\FieldError;
use App\Platform\Identity\Models\User;
use App\Platform\Support\Models\SupportGrant;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * A school admin lets the platform owner work in the current school as support for 1, 4 or 24 hours. One grant is
 * active at a time: one still active is revoked in the same transaction, so the new duration is what counts.
 * Needs platform.support.manage on the request's own access (the school admin's alone; support cannot extend
 * itself); with no signed-in access (a job, the console) it is refused.
 */
final readonly class GrantSupport
{
    public const string PERMISSION = 'platform.support.manage';

    public function __construct(private CurrentSchool $current) {}

    public function handle(int|string $hours): SupportGrant
    {
        $this->current->require();
        $user = self::authorize();

        $hours = is_string($hours) && ctype_digit($hours) ? (int) $hours : $hours;
        if (! is_int($hours) || ! in_array($hours, SupportGrant::DURATIONS, true)) {
            throw new FieldError('hours', 'support.access.hours_invalid');
        }

        return DB::transaction(function () use ($user, $hours): SupportGrant {
            foreach (SupportGrant::query()->active()->lockForUpdate()->get() as $active) {
                $active->revoked_at = now();
                $active->save();
            }

            return SupportGrant::query()->create([
                'granted_by_user_id' => $user->id,
                'expires_at' => now()->addHours($hours),
            ]);
        });
    }

    /** The signed-in user, if the request's access here may manage support grants. */
    public static function authorize(): User
    {
        $user = Auth::user();
        $access = AccessContext::current();

        if (! $user instanceof User || $access === null || $access->userId !== $user->id || ! $access->can(self::PERMISSION)) {
            throw new AuthorizationException;
        }

        return $user;
    }
}
