<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\GenerateDues;
use App\Modules\Fees\Actions\Input\PaymentLineInput;
use App\Modules\Fees\Actions\Input\RecordPaymentInput;
use App\Modules\Fees\Actions\RecordPayment;
use App\Modules\Fees\Actions\VoidPayment;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\PaymentMethod;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FeeRace;
use Tests\Support\LedgerChart;
use Tests\Support\RaceHolder;

/*
 * Voids at the same moment as other fee work (design 5.5), on two real connections: the other side is a RaceHolder
 * doing in SQL what the other Action does, in the same lock order. A void locks every fee enrolment of the payment's
 * students before the payment row (step 4 before step 6), so a sibling's dues run that holds its fee enrolment and
 * then wants the shared payment never waits on the void in a circle; and two voids of one payment void it once.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
});

/** FeeRace's school with Pema and Karma charged for March and one transfer of Nu. 40,000 for both, then $race. */
function vcRace(Closure $race): void
{
    FeeRace::run(function (FeeRace $r) use ($race): void {
        foreach (['Pema', 'Karma'] as $first) {
            app(GenerateDues::class)->handle($r->enrolment($first)->id, CarbonImmutable::parse('2026-03-01'));
        }
        $shared = app(RecordPayment::class)->handle(new RecordPaymentInput((string) Str::uuid7(), CarbonImmutable::parse('2026-03-12'), PaymentMethod::Mbob, LedgerChart::account('1100')->id, 'MB-9001', null, null,
            [new PaymentLineInput($r->enrolment('Pema')->student_id, Money::ngultrum(20_000)), new PaymentLineInput($r->enrolment('Karma')->student_id, Money::ngultrum(20_000))]));
        $race($r, $shared);
    }, ['Pema', 'Karma']);
}

it('a void waits for a sibling\'s dues run holding the shared payment, and both finish', function (): void {
    vcRace(function (FeeRace $r, FeePayment $shared): void {
        $karmaFe = FeeEnrolment::query()->where('enrolment_id', $r->enrolment('Karma')->id)->sole();

        // Karma's dues run, as GenerateDues takes its locks: her fee enrolment, then, a moment later, the shared
        // payment (step 6) and the journal counter (step 8).
        $holder = RaceHolder::start('fees_void_against_dues_holder', <<<'PHP'
            $pdo->prepare("select set_config('application_name', ?, false)")->execute([$c['name']]);
            $pdo->prepare('select id from fee_enrolments where id = ? for update')->execute([$c['fee_enrolment']]);
            $pdo->query('select pg_sleep(1)');
            $pdo->prepare('select id from fee_payments where id = ? for update')->execute([$c['payment']]);
            $pdo->prepare("select id from document_counters where counter_key = 'journal' for update")->execute();
            echo 'applying';
            PHP, ['school' => $r->school->id, 'fee_enrolment' => $karmaFe->id, 'payment' => $shared->id]);

        $started = microtime(true);
        app(VoidPayment::class)->handle($shared, 'The transfer was reversed');
        $waited = microtime(true) - $started;

        // The void waited at Karma's fee enrolment, holding no payment row yet: no circle, both finished.
        expect($holder->output())->toBe('applying')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and(FeePayment::query()->findOrFail($shared->id)->voided_at)->not->toBeNull()
            ->and(DB::table('journals')->where('kind', 'reversal')->count())->toBe(1);
    });
});

it('two voids of one payment at once void it once', function (): void {
    vcRace(function (FeeRace $r, FeePayment $shared): void {
        $fees = array_values(FeeEnrolment::query()->orderBy('id')->get(['id'])->map(fn (FeeEnrolment $fe): string => $fe->id)->all());

        // Another session voids it as VoidPayment does: the students, the fee enrolments, the payment, the columns.
        $holder = RaceHolder::start('fees_two_voids_holder', <<<'PHP'
            $pdo->prepare('select id from students where id in (?, ?) order by id for key share')->execute([$c['pema'], $c['karma']]);
            $pdo->prepare('select id from fee_enrolments where id in (?, ?) order by id for update')->execute([$c['fe1'], $c['fe2']]);
            $pdo->prepare('select id from fee_payments where id = ? for update')->execute([$c['payment']]);
            $pdo->prepare("update fee_payments set voided_at = now(), voided_by_user_id = ?, void_reason = 'Entered twice', updated_at = now() where id = ?")->execute([$c['user'], $c['payment']]);
            echo 'voiding';
            PHP, ['school' => $r->school->id, 'pema' => $r->enrolment('Pema')->student_id, 'karma' => $r->enrolment('Karma')->student_id, 'fe1' => $fees[0], 'fe2' => $fees[1], 'payment' => $shared->id, 'user' => $r->user->id]);

        $started = microtime(true);
        $refused = refusedWith(fn () => app(VoidPayment::class)->handle($shared, 'Entered twice'));
        $waited = microtime(true) - $started;

        // This void waited for the other, then found the payment voided under its lock: it reversed nothing.
        expect($holder->output())->toBe('voiding')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and($refused)->toBe('payment|fees.payment.void.already_voided')
            ->and(DB::table('journals')->where('kind', 'reversal')->count())->toBe(0);
    });
});
