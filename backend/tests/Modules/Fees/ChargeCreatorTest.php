<?php

declare(strict_types=1);

use App\Modules\Fees\ChargeSource;
use App\Modules\Fees\Contracts\ChargeCreator;
use App\Modules\Fees\FeeBasis;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeHead;
use App\Modules\Ledger\Models\AccountMapping;
use App\Modules\People\Models\Enrolment;
use App\Platform\Database\NotInTransaction;
use App\Platform\Database\Transactions;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ActsInSchool;
use Tests\Support\FeeDues;
use Tests\Support\FeeEnrolments;
use Tests\Support\FeePayments;
use Tests\Support\Money\ChecksBooksAfterEach;

/*
 * Fees\Contracts\ChargeCreator (design 4.2): another module (admissions, enrichment, library fines; Stage 5) adds a
 * charge to a student's dues, `source = module`, under a fee head it names by its system key, posted (P1), inside the
 * caller's own transaction, and once per origin: called again for the same origin it returns the same charge.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/** A head another module charges under, by its system key `library.fine`. */
function ccHead(): FeeHead
{
    return FeeHead::factory()->create(['code' => 'FIN', 'name' => 'Library fine', 'basis' => FeeBasis::AdHoc, 'system_key' => 'library.fine', 'income_account_id' => FeeDues::head('MIS')->income_account_id]);
}

function ccAdd(Enrolment $enrolment, string $originId, string $key = 'library.fine', int $ngultrum = 200): string
{
    return app(ChargeCreator::class)->add($enrolment->student_id, $enrolment->id, $key, Money::ngultrum($ngultrum), CarbonImmutable::parse('2026-11-30'), 'Library fine: book returned late', 'library.loan', $originId);
}

it('ChargeCreator is idempotent on its origin', function (): void {
    ['pema' => $pema] = FeePayments::school();
    ccHead();
    $origin = (string) Str::uuid7();

    [$first, $second] = Transactions::run(fn (): array => [ccAdd($pema, $origin), ccAdd($pema, $origin)]);

    $charge = FeeCharge::query()->findOrFail($first);
    expect($second)->toBe($first)
        ->and(FeeCharge::query()->where('source', ChargeSource::Module)->count())->toBe(1)
        ->and([$charge->source, $charge->basis, $charge->origin_type, $charge->origin_id, $charge->amount->format(), $charge->issued_on->toDateString(), $charge->description])
        ->toBe([ChargeSource::Module, FeeBasis::AdHoc, 'library.loan', $origin, 'Nu. 200.00', '2026-11-15', 'Library fine: book returned late'])
        ->and(DB::table('journals')->where('source_type', 'fees.charge')->where('source_id', $first)->pluck('source_event')->all())->toBe(['issued']);

    // A retry after the due date has passed and the head is archived still returns the charge.
    Carbon::setTestNow('2026-12-15 10:00:00');
    FeeHead::query()->where('system_key', 'library.fine')->sole()->forceFill(['archived_at' => now()])->save();
    expect(Transactions::run(fn (): string => ccAdd($pema, $origin)))->toBe($first)
        ->and(FeeCharge::query()->where('source', ChargeSource::Module)->count())->toBe(1);
    FeeHead::query()->where('system_key', 'library.fine')->sole()->forceFill(['archived_at' => null])->save();
    Carbon::setTestNow('2026-11-15 10:00:00');

    // Another origin is another charge.
    expect(Transactions::run(fn (): string => ccAdd($pema, (string) Str::uuid7())))->not->toBe($first);
});

it('ChargeCreator throws outside a transaction', function (): void {
    ['pema' => $pema] = FeePayments::school();
    ccHead();

    expect(fn () => ccAdd($pema, (string) Str::uuid7()))->toThrow(NotInTransaction::class)
        ->and(FeeCharge::query()->where('source', ChargeSource::Module)->count())->toBe(0);
});

it('ChargeCreator refuses a head it does not know', function (): void {
    ['pema' => $pema] = FeePayments::school();

    foreach (['library.fine', FeeHead::OPENING_BALANCE] as $key) {
        expect(refusedWith(fn () => Transactions::run(fn (): string => ccAdd($pema, (string) Str::uuid7(), $key))))->toBe('fee_head_id|fees.adhoc.head_unknown');
    }
});

it('ChargeCreator refuses to answer a second call for an origin with another charge', function (): void {
    ['pema' => $pema] = FeePayments::school();
    ccHead();
    $origin = (string) Str::uuid7();
    Transactions::run(fn (): string => ccAdd($pema, $origin));

    // The module believes it charged Nu. 999: it is told, not answered with the Nu. 200 charge.
    expect(fn () => Transactions::run(fn (): string => ccAdd($pema, $origin, ngultrum: 999)))->toThrow(LogicException::class)
        ->and(FeeCharge::query()->where('source', ChargeSource::Module)->count())->toBe(1);
});

it('ChargeCreator leaves nothing in its caller\'s transaction when it is refused', function (): void {
    // A school whose books hold nothing yet, so its receivable mapping can be taken away.
    ['section' => $section] = FeeDues::school();
    $pema = FeeEnrolments::enrol($section, 'Pema');
    ccHead();
    // The books refuse the charge's journal after its row is written (no receivable mapping).
    AccountMapping::query()->where('mapping_key', 'fees.receivable')->delete();
    ChecksBooksAfterEach::leaveUnchecked('the receivable mapping is taken away, so ledger:verify has nothing to tie to');

    // The caller catches the refusal and carries on: the charge row went with the refusal.
    $refused = Transactions::run(fn (): ?string => refusedWith(fn () => ccAdd($pema, (string) Str::uuid7())));
    expect($refused)->toBe('form|ledger.mapping_missing')
        ->and(FeeCharge::query()->where('source', ChargeSource::Module)->count())->toBe(0);
});
