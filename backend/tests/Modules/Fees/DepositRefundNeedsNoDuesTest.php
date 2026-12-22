<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\ApproveDepositRelease;
use App\Modules\Fees\DepositReleaseStatus;
use App\Modules\Fees\Models\FeeDepositRelease;
use App\Modules\Fees\Queries\DepositsHeld;
use App\Modules\Fees\Support\DepositNumbers;
use App\Modules\People\Models\Enrolment;
use App\Platform\Http\FieldError;
use App\Platform\Identity\Models\User;
use App\Platform\Settings\Actions\SaveSetting;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Carbon;
use Tests\Support\ActsInSchool;
use Tests\Support\DepositReleases;
use Tests\Support\FeeConcessions;
use Tests\Support\FeeDues;
use Tests\Support\FeePayments;

/*
 * The school's no-due rule for a security deposit (`fees.deposit.refund_needs_no_dues`; the pilot accountant's answers
 * 10 and 12 of 21 December 2026: the deposit is refunded against a no-due certificate). The fixture: Pema holds a
 * deposit of Nu. 12,500 and owes Nu. 12,500 of her March tuition.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * DepositReleases' school with the no-due rule switched on by the principal; the accountant signed in again.
 *
 * @return array{school: School, accountant: User, principal: User, student: string}
 */
function nduSchool(bool $on = true): array
{
    $fixture = DepositReleases::school();
    if ($on) {
        ActsInSchool::signedIn($fixture['school'], $fixture['principal']);
        app(SaveSetting::class)->handle(DepositNumbers::REFUND_NEEDS_NO_DUES_SETTING, true);
        ActsInSchool::signedIn($fixture['school'], $fixture['accountant']);
    }

    return $fixture;
}

/** The refusal of $ask as "field|key|message", or null when it went through. */
function nduRefusal(Closure $ask): ?string
{
    try {
        $ask();
    } catch (FieldError $e) {
        return "{$e->field}|{$e->messageKey}|{$e->message()}";
    }

    return null;
}

it('is off until the school switches it on: a refund may be asked while fees are owed, as before', function (): void {
    ['student' => $student] = nduSchool(on: false);

    expect(app(Settings::class)->bool(DepositNumbers::REFUND_NEEDS_NO_DUES_SETTING))->toBeFalse()
        ->and(DepositReleases::ask($student, 8_000, 2_500, 2_000)->status)->toBe(DepositReleaseStatus::Requested);
});

it('refuses a release that pays the deposit back while the student owes fees, and says what is owed', function (): void {
    ['student' => $student] = nduSchool();

    // Nothing for fees: the whole Nu. 12,500 would still be owed.
    expect(nduRefusal(fn () => DepositReleases::ask($student, 12_500, 0, 0)))
        ->toBe('refund_amount|fees.deposit.release.fees_owed|The student still owes Nu. 12,500.00 in fees, so the deposit cannot be paid back yet. Put what is owed in the part used for fees, or record the family\'s payment first. For a student who has left, settle their fees first. As typed, Nu. 12,500.00 would still be owed.')
        // Part of the fees from the deposit: Nu. 10,500 would still be owed.
        ->and(nduRefusal(fn () => DepositReleases::ask($student, 8_000, 2_500, 2_000)))->toContain('refund_amount|fees.deposit.release.fees_owed|The student still owes Nu. 12,500.00', 'As typed, Nu. 10,500.00 would still be owed.')
        // One ngultrum short.
        ->and(nduRefusal(fn () => DepositReleases::ask($student, 1, 0, 12_499)))->toContain('As typed, Nu. 1.00 would still be owed.')
        ->and(FeeDepositRelease::query()->count())->toBe(0)
        ->and(DepositsHeld::available($student)->format())->toBe('Nu. 12,500.00');
});

it('lets the release itself take the fees from the deposit, and pays back the rest', function (): void {
    ['student' => $student, 'school' => $school, 'principal' => $principal, 'accountant' => $accountant] = nduSchool();
    // The family pays Nu. 6,000: Nu. 6,500 is still owed.
    FeePayments::record([[$student, 6_000]], ref: 'MB-NDU-1');

    $release = DepositReleases::approved($school, $student, $principal, $accountant, refund: 6_000, damages: 0, fees: 6_500);

    expect($release->status)->toBe(DepositReleaseStatus::Approved);
    DepositReleases::assertTied($student);
});

it('never refuses a release with nothing paid back: damages and fees only', function (): void {
    ['student' => $student] = nduSchool();

    expect(DepositReleases::ask($student, 0, 2_500, 2_000)->status)->toBe(DepositReleaseStatus::Requested);
});

it('pays the whole deposit back once nothing is owed', function (): void {
    ['student' => $student] = nduSchool();
    FeePayments::record([[$student, 12_500]], ref: 'MB-NDU-2');

    expect(DepositReleases::ask($student, 12_500, 0, 0)->status)->toBe(DepositReleaseStatus::Requested);
});

it('refuses the approval when fees came to be owed after the release was asked, and approves it once they are paid', function (): void {
    ['student' => $student, 'school' => $school, 'principal' => $principal, 'accountant' => $accountant] = nduSchool();
    FeePayments::record([[$student, 12_500]], ref: 'MB-NDU-3');
    $release = DepositReleases::ask($student, 12_500, 0, 0);
    // April's tuition is charged meanwhile.
    $charged = FeeDues::generate(Enrolment::query()->where('student_id', $student)->sole(), '2026-04-01');
    expect($charged->charges)->toBe(1);

    ActsInSchool::signedIn($school, $principal);
    expect(nduRefusal(fn () => app(ApproveDepositRelease::class)->handle($release)))
        ->toBe('decision|fees.deposit.release.fees_owed_now|The student now owes fees that this release does not cover: Nu. 14,000.00 would still be owed. A deposit is paid back only when no fees are owed. Reject it, and the accountant asks again.')
        ->and($release->refresh()->status)->toBe(DepositReleaseStatus::Requested);

    ActsInSchool::signedIn($school, $accountant);
    FeePayments::record([[$student, 14_000]], ref: 'MB-NDU-4');
    $approved = FeeConcessions::decideAs($school, $principal, $accountant, fn (): FeeDepositRelease => app(ApproveDepositRelease::class)->handle($release));
    expect($approved->status)->toBe(DepositReleaseStatus::Approved);
    DepositReleases::assertTied($student);
});

it('refuses to mark the refund paid when fees came to be owed after the approval, says how much, and pays it once they are paid (review M2)', function (): void {
    ['student' => $student, 'school' => $school, 'principal' => $principal, 'accountant' => $accountant] = nduSchool();
    FeePayments::record([[$student, 12_500]], ref: 'MB-NDU-5');
    $release = DepositReleases::approved($school, $student, $principal, $accountant, 12_500, 0, 0);
    // April's tuition is charged between the approval and the day the money goes out.
    expect(FeeDues::generate(Enrolment::query()->where('student_id', $student)->sole(), '2026-04-01')->charges)->toBe(1);

    expect(nduRefusal(fn () => DepositReleases::markPaid($release)))
        ->toBe('release|fees.deposit.release.fees_owed_at_payment|The student now owes Nu. 14,000.00 in fees. A deposit is paid back only when no fees are owed. Record the family\'s payment first, then mark this paid.')
        ->and($release->refresh()->status)->toBe(DepositReleaseStatus::Approved);

    FeePayments::record([[$student, 14_000]], ref: 'MB-NDU-6');
    DepositReleases::markPaid($release);
    expect($release->refresh()->status)->toBe(DepositReleaseStatus::Paid);
    DepositReleases::assertTied($student);
});

it('marks a refund paid while fees are owed at a school without the no-due rule, as before', function (): void {
    ['student' => $student, 'school' => $school, 'principal' => $principal, 'accountant' => $accountant] = nduSchool(on: false);
    $release = DepositReleases::approved($school, $student, $principal, $accountant, 12_500, 0, 0);

    DepositReleases::markPaid($release);
    expect($release->refresh()->status)->toBe(DepositReleaseStatus::Paid);
});
