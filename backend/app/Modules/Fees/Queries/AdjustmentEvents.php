<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use App\Modules\Fees\Models\FeeRefund;
use App\Modules\Fees\Posting\RefundPaid;
use App\Modules\Fees\RefundStatus;
use App\Platform\Approvals\ApprovalDecision;
use App\Platform\Money\Money;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * What the principal and the auditor read of concessions, cancellations, write-offs and refunds (design 8.1, C14),
 * each dated as the statement dates it (carry 2): an adjustment and its reversal on its `effective_on` (its
 * journal's day); a refund asked for and decided on the school's day of `submitted_at` and `decided_at` (they post
 * nothing), paid on `paid_on` (P10's day, carry 1), and voided on its reversal's day in the books when it was paid
 * (ReversalDays), else on the day voided.
 */
final class AdjustmentEvents
{
    /**
     * Every event from $from to $to, in day order: day, kind (`concession`, `cancellation`, `write_off`,
     * `plan_discount`, each `…_reversed`, a discount's take-back being `plan_discount_reversed`; `refund_requested`, `refund_approved`, `refund_rejected`, `refund_paid`, `refund_voided`), the
     * student, the charge or voucher, the amount and the reason. The adjustments (a row per charge a concession
     * touches: many) are read as a stream with their students' names; the range's refund events (few) are merged in by
     * day.
     *
     * @return iterable<array{day: CarbonImmutable, kind: string, student: string, reference: string|null, amount: Money, reason: string|null}>
     */
    public static function between(CarbonImmutable $from, CarbonImmutable $to): iterable
    {
        $refunds = self::refunds($from, $to);
        $next = 0;

        $adjustments = DB::table('fee_charge_adjustments as a')->join('fee_charges as c', 'c.id', '=', 'a.fee_charge_id')->join('students as s', 's.id', '=', 'c.student_id')
            ->whereBetween('a.effective_on', [$from->toDateString(), $to->toDateString()])
            ->selectRaw("a.id, a.effective_on::text as effective_on, a.kind, a.reverses_adjustment_id is not null as reversal, s.first_name || ' ' || s.last_name as student, c.description, a.amount, a.reason")
            ->orderBy('a.effective_on')->orderBy('a.id')->lazy(500);
        foreach ($adjustments as $adjustment) {
            /** @var object{effective_on: string, kind: string, reversal: bool, student: string, description: string, amount: int|string, reason: string} $adjustment */
            $day = CarbonImmutable::parse($adjustment->effective_on);
            while (isset($refunds[$next]) && $refunds[$next]['day']->lessThan($day)) {
                yield $refunds[$next++];
            }
            yield [
                'day' => $day,
                'kind' => $adjustment->kind.($adjustment->reversal ? '_reversed' : ''),
                'student' => $adjustment->student,
                'reference' => $adjustment->description,
                'amount' => Money::chhetrum((int) $adjustment->amount),
                'reason' => $adjustment->reason,
            ];
        }
        while (isset($refunds[$next])) {
            yield $refunds[$next++];
        }
    }

    /**
     * What refunds asked for and not yet paid held of the advance as of $on (C12's two advance figures, carry 1): those
     * asked for by $on, not paid by it, and neither rejected nor voided by it. The rule is refundDays()' days, checked
     * here once; the read is bounded only by the refunds asked for by then (simplify #17).
     */
    public static function heldBy(CarbonImmutable $on): Money
    {
        $held = Money::zero();
        $asked = FeeRefund::query()->where('submitted_at', '<', $on->addDays(2)->toDateString())->get();
        foreach (self::refundDays($asked) as [$refund, $days]) {
            $ended = array_filter([$days['refund_paid'] ?? null, $days['refund_rejected'] ?? null, $days['refund_voided'] ?? null], fn (?CarbonImmutable $day): bool => $day !== null && ! $day->greaterThan($on));
            $requested = $days['refund_requested'] ?? null;
            if ($requested !== null && ! $requested->greaterThan($on) && $ended === []) {
                $held = $held->plus($refund->amount);
            }
        }

        return $held;
    }

    /**
     * The refund events from $from to $to, in day order.
     *
     * @return list<array{day: CarbonImmutable, kind: string, student: string, reference: string|null, amount: Money, reason: string|null}>
     */
    private static function refunds(CarbonImmutable $from, CarbonImmutable $to): array
    {
        // Any refund with a moment on or after the day before $from (a day's slack for the school's zone) may have an
        // event in the range; those asked for after $to have none.
        $since = $from->subDay()->toDateString();
        $refunds = FeeRefund::query()->with('student:id,first_name,last_name')
            ->where('submitted_at', '<', $to->addDays(2)->toDateString())
            ->where(fn ($query) => $query->where('submitted_at', '>=', $since)->orWhere('decided_at', '>=', $since)->orWhere('paid_on', '>=', $from->toDateString())->orWhere('voided_at', '>=', $since))
            ->orderBy('id')->get();

        $events = [];
        foreach (self::refundDays($refunds) as [$refund, $days]) {
            foreach ($days as $kind => $day) {
                if ($day->lessThan($from) || $day->greaterThan($to)) {
                    continue;
                }
                $events[] = [
                    'day' => $day,
                    'kind' => $kind,
                    'student' => $refund->student->fullName(),
                    'reference' => $refund->voucher_no,
                    'amount' => $refund->amount,
                    'reason' => $kind === 'refund_rejected' ? $refund->decision_reason : ($kind === 'refund_voided' ? $refund->void_reason : $refund->reason),
                ];
            }
        }
        usort($events, fn (array $a, array $b): int => [$a['day']->toDateString(), $a['kind']] <=> [$b['day']->toDateString(), $b['kind']]);

        return $events;
    }

    /**
     * Each refund with the day of each thing that happened to it.
     *
     * @param  iterable<FeeRefund>  $refunds
     * @return list<array{FeeRefund, array<string, CarbonImmutable>}>
     */
    private static function refundDays(iterable $refunds): array
    {
        $clock = app(SchoolClock::class);
        $list = [];
        $paidVoided = [];
        foreach ($refunds as $refund) {
            $list[] = $refund;
            if ($refund->status === RefundStatus::Void && $refund->paid_on !== null) {
                $paidVoided[$refund->id] = $refund->voided_at ?? $clock->now();
            }
        }
        $voidDays = ReversalDays::of(RefundPaid::SOURCE_TYPE, $paidVoided);
        $day = fn (CarbonImmutable $at): CarbonImmutable => CarbonImmutable::parse($clock->local($at)->toDateString());

        $all = [];
        foreach ($list as $refund) {
            $days = [];
            if ($refund->submitted_at !== null) {
                $days['refund_requested'] = $day($refund->submitted_at);
            }
            if ($refund->decided_at !== null) {
                $days[$refund->decision === ApprovalDecision::Rejected ? 'refund_rejected' : 'refund_approved'] = $day($refund->decided_at);
            }
            if ($refund->paid_on !== null) {
                $days['refund_paid'] = CarbonImmutable::parse($refund->paid_on->toDateString());
            }
            if ($refund->status === RefundStatus::Void) {
                $days['refund_voided'] = $voidDays[$refund->id] ?? $day($refund->voided_at ?? $clock->now());
            }
            $all[] = [$refund, $days];
        }

        return $all;
    }
}
