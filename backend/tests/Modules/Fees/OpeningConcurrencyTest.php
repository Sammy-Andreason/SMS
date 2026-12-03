<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\ConfirmOpeningImport;
use App\Modules\Fees\Actions\RecordOpeningCredit;
use App\Modules\Fees\Models\FeeOpeningImport;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\OpeningImportStatus;
use App\Modules\Fees\PaymentMethod;
use App\Platform\Money\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Support\FeeRace;
use Tests\Support\RaceHolder;

/*
 * Opening balances at the same moment (C15 review M5), on two real connections (the second-process pattern): two
 * confirms of one import, and two opening entries for one student. The other side is a RaceHolder doing in SQL what
 * the other Action does, in the same lock order.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
});

it('two confirms of one import: the second waits on the import and is refused', function (): void {
    FeeRace::run(function (FeeRace $r): void {
        $import = FeeOpeningImport::factory()->create(['uploaded_by_user_id' => $r->user->id, 'summary' => ['students' => 1]]);
        // The other tab's confirm, as ConfirmOpeningImport does it: the import locked, then marked committing.
        $holder = RaceHolder::start('fees_opening_confirm_holder', <<<'PHP'
            $pdo->prepare('select id from fee_opening_imports where id = ? for update')->execute([$c['import']]);
            $pdo->prepare("update fee_opening_imports set status = 'committing', updated_at = now() where id = ?")->execute([$c['import']]);
            echo 'confirmed';
            PHP, ['school' => $r->school->id, 'import' => $import->id]);

        $started = microtime(true);
        $refusal = refusedWith(fn () => app(ConfirmOpeningImport::class)->handle($import));
        $waited = microtime(true) - $started;

        expect($holder->output())->toBe('confirmed')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and($refusal)->toBe('import|fees.opening.import.not_ready')
            ->and($import->refresh()->status)->toBe(OpeningImportStatus::Committing);
    });
});

it('two opening entries for one student: the second waits on the fee enrolments and is refused', function (): void {
    FeeRace::run(function (FeeRace $r): void {
        $pema = $r->enrolment('Pema');
        // The other entry, as RecordOpeningCredit writes it: the student's fee enrolments locked, the credit and its line.
        $holder = RaceHolder::start('fees_opening_entry_holder', <<<'PHP'
            $pdo->prepare('select id from fee_enrolments where enrolment_id = ? for update')->execute([$c['enrolment']]);
            $pdo->prepare("insert into fee_payments (id, school_id, receipt_no, received_on, entry_date, method, amount, recorded_by_user_id, recorded_at, payload_hash, created_at, updated_at) values (?, ?, 'OPN-2026-000901', '2026-03-01', '2026-03-01', 'opening', 50000, ?, now(), 'other', now(), now())")
                ->execute([$c['payment'], $c['school'], $c['user']]);
            $pdo->prepare('insert into fee_payment_lines (id, school_id, fee_payment_id, student_id, amount, created_at, updated_at) values (?, ?, ?, ?, 50000, now(), now())')
                ->execute([$c['line'], $c['school'], $c['payment'], $c['student']]);
            echo 'entered';
            PHP, ['school' => $r->school->id, 'enrolment' => $pema->id, 'payment' => (string) Str::uuid7(), 'line' => (string) Str::uuid7(), 'student' => $pema->student_id, 'user' => $r->user->id]);

        $started = microtime(true);
        $refusal = refusedWith(fn () => app(RecordOpeningCredit::class)->handle($pema->student_id, Money::ngultrum(600)));
        $waited = microtime(true) - $started;

        expect($holder->output())->toBe('entered')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and($refusal)->toBe('student_id|fees.opening.already_entered')
            ->and(FeePayment::query()->where('method', PaymentMethod::Opening)->pluck('receipt_no')->all())->toBe(['OPN-2026-000901']);
    });
});
