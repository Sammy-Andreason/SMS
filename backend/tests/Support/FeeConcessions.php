<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Fees\Actions\ApproveConcession;
use App\Modules\Fees\Actions\ProposeConcession;
use App\Modules\Fees\ConcessionMethod;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeChargeAdjustment;
use App\Modules\Fees\Models\FeeConcession;
use App\Modules\Fees\Models\FeeConcessionType;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\StaffRole;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Str;

/**
 * The concession tests' fixtures (ConcessionsTest, ApprovalsScreenTest), on FeeDues::school(): proposing as its
 * accountant, deciding as a principal, and the adjustments dues generation wrote.
 */
final class FeeConcessions
{
    /** A staff user of $school holding every one of $roles (the maker who is also principal, D34). Leaves no school set. */
    public static function userWith(School $school, Role ...$roles): User
    {
        ActsInSchool::none();
        $email = 'c'.Str::lower(Str::random(12)).'@example.com';
        $user = ActsInSchool::userWithRole($school, $roles[0], $email);
        $staff = ActsInSchool::staffOf($school, $email);
        inSchool($school, function () use ($staff, $roles): void {
            foreach (array_slice($roles, 1) as $role) {
                StaffRole::factory()->create(['staff_id' => $staff->id, 'role' => $role]);
            }
        });

        return $user;
    }

    /** A concession of the school's Scholarship type on tuition for $enrolment, proposed by whoever is signed in. */
    public static function propose(Enrolment $enrolment, ?string $rate = '0.25', ?int $fixedNgultrum = null, string $from = '2026-03-01', ?string $to = null, string $head = 'TUI', string $type = 'Scholarship'): FeeConcession
    {
        return app(ProposeConcession::class)->handle(
            $enrolment,
            FeeConcessionType::query()->where('name', $type)->sole(),
            FeeDues::head($head),
            $fixedNgultrum === null ? ConcessionMethod::Percent : ConcessionMethod::FixedPerMonth,
            $fixedNgultrum === null ? $rate : null,
            $fixedNgultrum === null ? null : Money::ngultrum($fixedNgultrum),
            CarbonImmutable::parse($from),
            $to === null ? null : CarbonImmutable::parse($to),
            'Merit scholarship',
        );
    }

    /** $concession approved by $principal (signed in for it), then $back signed in again. */
    public static function approve(School $school, FeeConcession $concession, User $principal, User $back): FeeConcession
    {
        return self::decideAs($school, $principal, $back, fn (): FeeConcession => app(ApproveConcession::class)->handle($concession));
    }

    /**
     * $decide run with $decider signed in, then $back signed in again, whatever $decide does (the concession and the
     * cancellation tests' approvals).
     *
     * @template T
     *
     * @param  Closure(): T  $decide
     * @return T
     */
    public static function decideAs(School $school, User $decider, User $back, Closure $decide): mixed
    {
        ActsInSchool::signedIn($school, $decider);
        try {
            return $decide();
        } finally {
            ActsInSchool::signedIn($school, $back);
        }
    }

    /**
     * The enrolment's charges with their concession adjustments, as [covers, amount, [adjustment amounts]], by the months they cover.
     *
     * @return list<array{string, string, list<string>}>
     */
    public static function rows(Enrolment $enrolment): array
    {
        return array_values(FeeCharge::query()->where('enrolment_id', $enrolment->id)->orderBy('covers_from')->orderBy('id')->get()
            ->map(fn (FeeCharge $charge): array => [
                ($charge->covers_from?->toDateString() ?? '').'..'.($charge->covers_to?->toDateString() ?? ''),
                $charge->amount->format(),
                array_values(FeeChargeAdjustment::query()->where('fee_charge_id', $charge->id)->orderBy('id')->get()
                    ->map(fn (FeeChargeAdjustment $adjustment): string => $adjustment->amount->format())->all()),
            ])->all());
    }
}
