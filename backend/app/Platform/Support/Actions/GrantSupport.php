<?php

declare(strict_types=1);

namespace App\Platform\Support\Actions;

use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Violation;
use App\Platform\Http\FieldError;
use App\Platform\Identity\Models\User;
use App\Platform\Support\Models\SupportGrant;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * A school admin lets the platform owner work in the current school as support for 1, 4 or 24 hours. One grant is
 * open at a time (support_grants_one_open): every unrevoked grant, expired or not, is revoked in the same
 * transaction, so the new duration is what counts; a grant that loses a race to another is a FieldError on hours.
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

        try {
            return DB::transaction(function () use ($user, $hours): SupportGrant {
                // Every grant not yet revoked, expired ones too: the database allows one per school
                // (support_grants_one_open). An expired one keeps its end, as it already stopped counting.
                foreach (SupportGrant::query()->whereNull('revoked_at')->lockForUpdate()->get() as $open) {
                    $open->revoked_at = now();
                    $open->save();
                }

                return SupportGrant::query()->create([
                    'granted_by_user_id' => $user->id,
                    'expires_at' => now()->addHours($hours),
                ]);
            });
        } catch (UniqueConstraintViolationException $e) {
            // Another admin's grant went in between this one's stamping and its insert (no row to lock yet).
            if (Violation::constraint($e) === 'support_grants_one_open') {
                throw new FieldError('hours', 'support.access.grant_raced');
            }

            throw $e;
        }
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
