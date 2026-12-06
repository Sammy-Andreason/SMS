<?php

declare(strict_types=1);

use App\Modules\Banking\Actions\EnsureBankAccounts;
use App\Modules\Banking\Models\BankAccount;
use App\Modules\Banking\Models\BankStatement;
use App\Platform\Files\Models\StoredFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BankStatements;
use Tests\Support\BillRace;
use Tests\Support\RaceHolder;

/*
 * The same statement file imported twice at the same moment (plan F2, review M10; Review Focus 2), on two real
 * connections: the other side is a RaceHolder that holds the bank's details row FOR UPDATE, as ImportStatement does,
 * and writes the statement of the file, holding until it commits. The import here waits on the row, then finds the
 * file imported: refused, and nothing of it written. One statement, one refusal.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-28 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
});

it('the same file imported twice at once gives one statement and one refusal', function (): void {
    BillRace::run(function (BillRace $r): void {
        app(EnsureBankAccounts::class)->handle();
        BankStatements::format();
        $bank = BankStatements::bank();
        $bytes = (string) file_get_contents(base_path('tests/Fixtures/statements/plain.csv'));

        $holder = RaceHolder::start('banking_statement_holder', <<<'PHP'
            $pdo->prepare('select id from bank_accounts where id = ? for update')->execute([$c['bank']]);
            $pdo->prepare("insert into files (id, school_id, disk, path, mime, size_bytes, sha256, original_name, uploaded_by_user_id, retention, created_at, updated_at) values (?, ?, 'files', ?, 'text/csv', ?, ?, 'plain.csv', ?, 'keep', now(), now())")
                ->execute([$c['file'], $c['school'], 'schools/'.$c['school'].'/banking/2026/'.$c['file'].'.csv', $c['size'], $c['sha'], $c['user']]);
            $pdo->prepare("insert into bank_statements (id, school_id, bank_account_id, period_from, period_to, opening_balance_amount, opening_sign, closing_balance_amount, closing_sign, file_id, file_sha256, imported_by_user_id, imported_at, line_count, new_line_count, created_at, updated_at) values (?, ?, ?, '2026-11-03', '2026-11-12', 1000000, 'credit', 1120000, 'credit', ?, ?, ?, now(), 4, 0, now(), now())")
                ->execute([$c['statement'], $c['school'], $c['bank'], $c['file'], $c['sha'], $c['user']]);
            echo 'imported';
            PHP, [
            'school' => $r->school->id, 'bank' => $bank->id, 'file' => (string) Str::uuid7(), 'statement' => (string) Str::uuid7(),
            'sha' => hash('sha256', $bytes), 'size' => (string) strlen($bytes), 'user' => $r->other->id,
        ]);

        $started = microtime(true);
        $refused = refusedWith(fn () => BankStatements::import(BankStatements::fixture('plain.csv')));
        $waited = microtime(true) - $started;

        expect($holder->output())->toBe('imported')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and($refused)->toBe('file|banking.statement.duplicate_file')
            ->and(BankStatement::query()->count())->toBe(1)
            ->and(DB::table('bank_statement_lines')->count())->toBe(0)
            ->and(StoredFile::query()->where('original_name', 'plain.csv')->count())->toBe(1)
            ->and(BankAccount::query()->count())->toBe(1);
    });
});
