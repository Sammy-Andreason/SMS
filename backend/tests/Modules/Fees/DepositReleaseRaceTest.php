<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\ApproveDepositRelease;
use App\Modules\Fees\Actions\GenerateDues;
use App\Modules\Fees\Actions\Input\RecordDepositInput;
use App\Modules\Fees\Actions\RecordDeposit;
use App\Modules\Fees\Actions\RequestDepositRelease;
use App\Modules\Fees\Actions\VoidDeposit;
use App\Modules\Fees\DepositReleaseStatus;
use App\Modules\Fees\Models\FeeDeposit;
use App\Modules\Fees\Models\FeeDepositRelease;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\PaymentMethod;
use App\Modules\Fees\Posting\DepositReceived;
use App\Modules\Fees\Queries\DepositsHeld;
use App\Modules\Fees\Support\DepositNumbers;
use App\Modules\Ledger\Contracts\PartyBalances;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\People\Models\Enrolment;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use App\Platform\Numbering\Numbering;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FeeRace;
use Tests\Support\LedgerChart;
use Tests\Support\RaceHolder;

/*
 * Releases of a security deposit at the same moment as other work on the same deposit (pilot plan B2.4b; Review
 * Focus 3; review I7), on two real connections: the other side is a RaceHolder doing in SQL what the other Action does,
 * in the same lock order (the student's fee enrolments first). Whichever is second waits, then sees what the first
 * committed, so the held figure never goes below nothing; and an approval numbering a payment from the deposit takes
 * the deposit counter before the journal counter, as RecordDeposit does, so the two never deadlock.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
});

/** $enrolment's deposit of $ngultrum, recorded and committed (FeeRace's accountant). */
function drrDeposit(Enrolment $enrolment, int $ngultrum, string $ref): FeeDeposit
{
    return app(RecordDeposit::class)->handle(new RecordDepositInput((string) Str::uuid7(), $enrolment->student_id, Money::ngultrum($ngultrum), CarbonImmutable::parse('2026-03-12'), PaymentMethod::BankTransfer, LedgerChart::account('1100')->id, $ref));
}

/** Signs in a principal for the race (deleted by the caller after FeeRace's purge). */
function drrPrincipal(): User
{
    $principal = User::factory()->create(['display_name' => 'Karma Choden']);
    Auth::guard('web')->setUser($principal);
    app()->instance(AccessContext::class, new AccessContext($principal->id, [Role::Principal], null, [], null, app(PermissionRegistry::class)));

    return $principal;
}

it('refuses the second of two releases asked at the same moment that together exceed Nu. 12,500', function (): void {
    FeeRace::run(function (FeeRace $r): void {
        $pema = $r->enrolment('Pema');
        drrDeposit($pema, 12_500, 'BT-7001');
        // The other clerk asks for Nu. 10,000 back, as RequestDepositRelease does: Pema's fee enrolments first.
        $holder = RaceHolder::start('fees_two_releases_holder', <<<'PHP'
            $pdo->prepare('select id from students where id = ? for key share')->execute([$c['student']]);
            $pdo->prepare('select id from fee_enrolments where id = ? for update')->execute([$c['fee_enrolment']]);
            $pdo->prepare("insert into fee_deposit_releases (id, school_id, student_id, refund_amount, damages_amount, fees_amount, reason, status, requested_on, submitted_by_user_id, submitted_at, created_at, updated_at) values (gen_random_uuid(), ?, ?, 1000000, 0, 0, 'The student has left', 'requested', '2026-11-15', ?, now(), now(), now())")
                ->execute([$c['school'], $c['student'], $c['user']]);
            echo 'asked';
            PHP, ['school' => $r->school->id, 'student' => $pema->student_id, 'fee_enrolment' => FeeEnrolment::query()->sole()->id, 'user' => $r->user->id]);

        $started = microtime(true);
        $refused = refusedWith(fn () => app(RequestDepositRelease::class)->handle($pema->student_id, Money::ngultrum(5_000), Money::zero(), Money::zero(), 'The student has left'));
        $waited = microtime(true) - $started;

        // It waited at her fee enrolments, then saw only Nu. 2,500 free.
        expect($holder->output())->toBe('asked')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and($refused)->toBe('form|fees.deposit.release.more_than_held')
            ->and(FeeDepositRelease::query()->count())->toBe(1)
            ->and(DepositsHeld::available($pema->student_id)->format())->toBe('Nu. 2,500.00');
    });
});

it('serialises an approval and a void of the deposit it draws on: one wins, and the books agree with the held figure', function (): void {
    $principal = null;
    try {
        FeeRace::run(function (FeeRace $r) use (&$principal): void {
            $pema = $r->enrolment('Pema');
            $first = drrDeposit($pema, 12_500, 'BT-7001');
            drrDeposit($pema, 5_000, 'BT-7002');
            // Nu. 10,000 kept for damages, asked by the accountant.
            $release = app(RequestDepositRelease::class)->handle($pema->student_id, Money::zero(), Money::ngultrum(10_000), Money::zero(), 'Broken furniture');
            $principal = drrPrincipal();

            // The approval first, its transaction still open while the void of the Nu. 12,500 deposit waits at the
            // student's fee enrolments, as VoidDeposit takes them.
            DB::beginTransaction();
            app(ApproveDepositRelease::class)->handle($release);
            $holder = RaceHolder::startBlocked('fees_void_against_release_holder', <<<'PHP'
                $pdo->prepare('select id from students where id = ? for key share')->execute([$c['student']]);
                $pdo->prepare('select id from fee_enrolments where id = ? for update')->execute([$c['fee_enrolment']]);
                $pdo->prepare('select id from fee_deposits where id = ? for update')->execute([$c['deposit']]);
                $pdo->exec('savepoint void');
                try {
                    $pdo->prepare("update fee_deposits set voided_at = now(), voided_by_user_id = ?, void_reason = 'Entered twice', updated_at = now() where id = ?")
                        ->execute([$c['user'], $c['deposit']]);
                    echo 'voided';
                } catch (PDOException $e) {
                    $pdo->exec('rollback to savepoint void');
                    echo trim((string) strtok(substr($e->getMessage(), strpos($e->getMessage(), 'ERROR:') + 6), ':'));
                }
                PHP, ['school' => $r->school->id, 'student' => $pema->student_id, 'fee_enrolment' => FeeEnrolment::query()->sole()->id, 'deposit' => $first->id, 'user' => $r->user->id]);
            DB::commit();

            // The void came second and was refused: Nu. 7,500 held, in the books and in the subledger.
            expect($holder->output())->toBe('fee_deposits_held')
                ->and($first->refresh()->voided_at)->toBeNull()
                ->and($release->refresh()->status)->toBe(DepositReleaseStatus::Approved)
                ->and(DepositsHeld::perStudent()[$pema->student_id]->format())->toBe('Nu. 7,500.00')
                ->and(app(PartyBalances::class)->balance(DepositReceived::HELD, PartyKind::Student, $pema->student_id)->format())->toBe('Nu. 7,500.00');
        });
    } finally {
        $principal?->delete();
    }
});

it('makes VoidDeposit wait for a release asked at the same moment, then refuse the void the release leaves no room for (final review A, m17)', function (): void {
    FeeRace::run(function (FeeRace $r): void {
        $pema = $r->enrolment('Pema');
        $first = drrDeposit($pema, 12_500, 'BT-7001');
        drrDeposit($pema, 5_000, 'BT-7002');
        // The other clerk asks for Nu. 10,000 back, as RequestDepositRelease does: Pema's fee enrolments first.
        $holder = RaceHolder::start('fees_release_against_void_holder', <<<'PHP'
            $pdo->prepare('select id from students where id = ? for key share')->execute([$c['student']]);
            $pdo->prepare('select id from fee_enrolments where id = ? for update')->execute([$c['fee_enrolment']]);
            $pdo->prepare("insert into fee_deposit_releases (id, school_id, student_id, refund_amount, damages_amount, fees_amount, reason, status, requested_on, submitted_by_user_id, submitted_at, created_at, updated_at) values (gen_random_uuid(), ?, ?, 1000000, 0, 0, 'The student has left', 'requested', '2026-11-15', ?, now(), now(), now())")
                ->execute([$c['school'], $c['student'], $c['user']]);
            echo 'asked';
            PHP, ['school' => $r->school->id, 'student' => $pema->student_id, 'fee_enrolment' => FeeEnrolment::query()->sole()->id, 'user' => $r->user->id]);

        // The void of the Nu. 12,500 deposit, through the Action: it waits at her fee enrolments, then sees the release
        // and only Nu. 7,500 free, so it refuses rather than leave the release drawing on money no longer held.
        $started = microtime(true);
        $refused = refusedWith(fn () => app(VoidDeposit::class)->handle($first, 'Entered twice'));
        $waited = microtime(true) - $started;

        expect($holder->output())->toBe('asked')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and($refused)->toBe('deposit|fees.deposit.void.released')
            ->and($first->refresh()->voided_at)->toBeNull()
            ->and(DepositsHeld::available($pema->student_id)->format())->toBe('Nu. 7,500.00')
            ->and(app(PartyBalances::class)->balance(DepositReceived::HELD, PartyKind::Student, $pema->student_id)->format())->toBe('Nu. 17,500.00');
    });
});

it('lets an approval with a fees part and a new deposit of another student run at the same moment without a deadlock', function (): void {
    $principal = null;
    try {
        FeeRace::run(function (FeeRace $r) use (&$principal): void {
            $pema = $r->enrolment('Pema');
            app(GenerateDues::class)->handle($pema->id, CarbonImmutable::parse('2026-03-01'));
            drrDeposit($pema, 12_500, 'BT-7001');
            $release = app(RequestDepositRelease::class)->handle($pema->student_id, Money::zero(), Money::zero(), Money::ngultrum(2_000), 'Fees owed');
            $principal = drrPrincipal();
            // Karma's deposit recorded at the same moment, as RecordDeposit numbers it: the month, then the deposit
            // counter, then the journal counter, each held until it commits. It pauses a second between the two
            // counters (m17), so an approval that took the journal counter first would deadlock with it here.
            $karma = $r->enrolment('Karma');
            $holder = RaceHolder::start('fees_deposit_against_release_holder', <<<'PHP'
                $pdo->prepare('select id from students where id = ? for key share')->execute([$c['student']]);
                $pdo->prepare('select id from fee_enrolments where id = ? for update')->execute([$c['fee_enrolment']]);
                $next = $c['next'];
                $deposit = $pdo->prepare($next);
                $deposit->execute([$c['id1'], $c['school'], 'deposit', '2026']);
                $pdo->prepare("select set_config('application_name', ?, false)")->execute([$c['name']]);
                $pdo->query('select pg_sleep(1)');
                $journal = $pdo->prepare($next);
                $journal->execute([$c['id2'], $c['school'], 'journal', '2026']);
                echo 'numbered '.$deposit->fetchColumn().' '.$journal->fetchColumn();
                PHP, ['school' => $r->school->id, 'student' => $karma->student_id, 'fee_enrolment' => FeeEnrolment::query()->whereHas('enrolment', fn ($q) => $q->where('student_id', $karma->student_id))->sole()->id,
                'next' => Numbering::NEXT, 'id1' => (string) Str::uuid7(), 'id2' => (string) Str::uuid7()]);

            $started = microtime(true);
            app(ApproveDepositRelease::class)->handle($release);
            $waited = microtime(true) - $started;

            // It waited for the deposit counter, then took the next number: no deadlock, no gap.
            expect($holder->output())->toStartWith('numbered 2 ')
                ->and($waited)->toBeGreaterThan(0.5)
                ->and(FeePayment::query()->where('method', PaymentMethod::Deposit)->sole()->receipt_no)->toBe('DEP-2026-000003')
                ->and(app(Numbering::class)->issued(DepositNumbers::COUNTER, '2026'))->toBe(3);
        }, ['Pema', 'Karma']);
    } finally {
        $principal?->delete();
    }
});
