<?php

declare(strict_types=1);

use App\Modules\Banking\Actions\DismissStatementImport;
use App\Modules\Banking\Actions\ImportStatement;
use App\Modules\Banking\BalanceSign;
use App\Modules\Banking\Events\StatementImported;
use App\Modules\Banking\Jobs\ImportBankStatementJob;
use App\Modules\Banking\Ledger\BankingAccountUsage;
use App\Modules\Banking\Models\BankStatement;
use App\Modules\Banking\Models\BankStatementImport;
use App\Modules\Banking\Models\BankStatementLine;
use App\Modules\Banking\StatementImportStatus;
use App\Modules\Banking\Support\OverlapConfirmation;
use App\Modules\Fees\Calculation\BankRefKey;
use App\Platform\Audit\AuditVia;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\Role;
use App\Platform\Files\FileStore;
use App\Platform\Files\Models\StoredFile;
use App\Platform\Http\FieldError;
use App\Platform\Money\Money;
use App\Platform\Support\ReferenceKey;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;
use Tests\Support\ActsInSchool;
use Tests\Support\Banking;
use Tests\Support\BankStatements;
use Tests\Support\LedgerChart;
use Tests\Support\XlsxFormulas;

/*
 * Statement import (design 3.10, 7.2, 9.1; plan F2, D44; Review Focus 2 and 9): a CSV or Excel statement read with
 * the bank account's saved column map, checked (the balances add up), stored, and its lines added once each: the
 * same file is refused, an overlapping statement adds only its new lines, two genuine identical lines of one day both
 * stay. A file that is not what the map expects is refused in words with its row, and nothing is imported. It posts
 * nothing to the ledger.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-28 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * The refusal $run throws, as `field|key`, with its message.
 *
 * @return array{string, string}
 */
function siRefusal(Closure $run): array
{
    try {
        $run();
    } catch (FieldError $e) {
        return [$e->field.'|'.$e->messageKey, $e->message()];
    }

    return ['', ''];
}

it('imports a CSV and an Excel fixture', function (): void {
    Banking::books();
    BankStatements::format();

    $csv = BankStatements::import(BankStatements::fixture('plain.csv'));
    expect($csv)->toBeInstanceOf(BankStatement::class);
    assert($csv instanceof BankStatement);
    expect($csv->period_from->toDateString())->toBe('2026-11-03')
        ->and($csv->period_to->toDateString())->toBe('2026-11-12')
        ->and($csv->opening_balance_amount)->toEqual(Money::ngultrum(10000))
        ->and($csv->opening_sign)->toBe(BalanceSign::Credit)
        ->and($csv->closing_balance_amount)->toEqual(Money::ngultrum(11200))
        ->and($csv->line_count)->toBe(4)
        ->and($csv->new_line_count)->toBe(4);

    $lines = BankStatementLine::query()->where('bank_statement_id', $csv->id)->orderBy('line_no')->get()->values()->all();
    expect(array_map(fn (BankStatementLine $l): string => $l->description, $lines))->toBe(['Fee deposit', 'Service charge', 'Cheque paid', '-REVERSAL of charge'])
        ->and($lines[0]->money_in_amount)->toEqual(Money::ngultrum(2500))
        ->and($lines[0]->money_out_amount)->toEqual(Money::zero())
        ->and($lines[0]->reference)->toBe('FT-1001')
        ->and($lines[0]->reference_key)->toBe('FT1001')
        ->and($lines[0]->balance_amount)->toEqual(Money::ngultrum(12500))
        ->and($lines[0]->balance_sign)->toBe(BalanceSign::Credit)
        ->and($lines[1]->money_out_amount)->toEqual(Money::ngultrum(150))
        ->and($lines[1]->reference)->toBeNull()
        ->and($lines[2]->reference_key)->toBe('CHQ000123')
        ->and($lines[3]->money_in_amount)->toEqual(Money::ngultrum(50));

    // The file is stored as uploaded, and the audit has the counts.
    $file = StoredFile::query()->findOrFail($csv->file_id);
    expect(app(FileStore::class)->contents($file))->toBe(file_get_contents(base_path('tests/Fixtures/statements/plain.csv')))
        ->and($csv->file_sha256)->toBe(hash('sha256', (string) file_get_contents(base_path('tests/Fixtures/statements/plain.csv'))));
    $audit = AuditEvent::query()->where('action', ImportStatement::AUDIT)->sole();
    expect($audit->after)->toMatchArray(['line_count' => 4, 'new_line_count' => 4, 'known_line_count' => 0]);

    $xlsx = BankStatements::import(BankStatements::fixture('plain.xlsx'));
    assert($xlsx instanceof BankStatement);
    $lines = BankStatementLine::query()->where('bank_statement_id', $xlsx->id)->orderBy('line_no')->get()->values()->all();
    expect($xlsx->opening_balance_amount)->toEqual(Money::ngultrum(11200))
        ->and($xlsx->closing_balance_amount)->toEqual(Money::ngultrum(13700))
        ->and(array_map(fn (BankStatementLine $l): string => $l->txn_date->toDateString(), $lines))->toBe(['2026-11-20', '2026-11-22', '2026-11-25'])
        ->and(array_map(fn (BankStatementLine $l): string => $l->description, $lines))->toBe(['Fee deposit', '+Interest credit', '@Service charge'])
        ->and($lines[1]->money_in_amount)->toEqual(Money::chhetrum(1250))
        ->and($lines[2]->money_out_amount)->toEqual(Money::chhetrum(51250))
        ->and($lines[1]->balance_amount)->toEqual(Money::chhetrum(1421250));

    // Nothing is posted to the ledger by an import.
    expect(DB::table('journals')->where('source_type', 'like', 'banking.%')->count())->toBe(0);
});

it('the same file is refused', function (): void {
    Banking::books();
    BankStatements::format();
    BankStatements::import(BankStatements::fixture('plain.csv'));

    expect(siRefusal(fn () => BankStatements::import(BankStatements::fixture('plain.csv')))[0])->toBe('file|banking.statement.duplicate_file')
        ->and(BankStatement::query()->count())->toBe(1)
        ->and(BankStatementLine::query()->count())->toBe(4);
});

it('an overlapping statement adds only new lines', function (): void {
    Banking::books();
    BankStatements::format();
    BankStatements::import(BankStatements::fixture('plain.csv'));

    $preview = app(ImportStatement::class)->preview(BankStatements::bank(), BankStatements::fixture('overlap.csv'), null);
    expect($preview['new'])->toBe(2)->and($preview['known'])->toBe(2)->and($preview['agrees'])->toBeTrue()->and($preview['gap'])->toBeNull();

    $overlap = BankStatements::import(BankStatements::fixture('overlap.csv'));
    assert($overlap instanceof BankStatement);
    expect($overlap->line_count)->toBe(4)->and($overlap->new_line_count)->toBe(2)
        ->and(BankStatementLine::query()->where('bank_statement_id', $overlap->id)->orderBy('line_no')->pluck('description')->all())->toBe(['Fee deposit', 'Supplier payment'])
        ->and(BankStatementLine::query()->count())->toBe(6);
});

it('warns of a gap after the last statement and of a start before the switch-over, on the preview only', function (): void {
    Banking::books();
    BankStatements::format();
    BankStatements::import(BankStatements::fixture('same-day-twins.csv'));

    // The last statement ends on 20 Nov; plain.xlsx starts on 20 Nov: no gap. plain.csv after the twins: none either
    // way, as it starts before. A statement from 25 Nov after one ending 20 Nov leaves 21 to 24 Nov.
    BankStatements::format(BankStatements::plainFormat());
    $preview = app(ImportStatement::class)->preview(BankStatements::bank(), BankStatements::upload(BankStatements::csv([['25/11/2026', 'Fee deposit', 'FT-9', '', '100.00']])), BankStatements::balances(0, 100));
    $gap = $preview['gap'];
    expect($gap)->not->toBeNull();
    assert($gap !== null);
    expect($gap['from']->toDateString())->toBe('2026-11-21')
        ->and($gap['to']->toDateString())->toBe('2026-11-24')
        ->and($preview['before_switch_over'])->toBeFalse();

    // The books switched over on 1 November 2026: a statement from October is allowed, and said so.
    $early = BankStatements::upload(BankStatements::csv([['30/10/2026', 'Fee deposit', 'FT-8', '', '100.00'], ['02/11/2026', 'Fee deposit', 'FT-10', '', '100.00']]));
    $preview = app(ImportStatement::class)->preview(BankStatements::bank(), $early, BankStatements::balances(0, 200));
    expect($preview['before_switch_over'])->toBeTrue();
    expect(BankStatements::import($early, BankStatements::balances(0, 200)))->toBeInstanceOf(BankStatement::class);
});

it('a statement whose balances do not add up is refused', function (): void {
    Banking::books();
    BankStatements::format();

    $preview = app(ImportStatement::class)->preview(BankStatements::bank(), BankStatements::fixture('bad-balance.csv'), null);
    expect($preview['agrees'])->toBeFalse();
    expect(siRefusal(fn () => BankStatements::import(BankStatements::fixture('bad-balance.csv')))[0])->toBe('file|banking.statement.balance_mismatch')
        ->and(BankStatement::query()->count())->toBe(0)
        ->and(StoredFile::query()->count())->toBe(0);
});

it('two identical genuine lines on one day both survive, and importing again adds neither', function (): void {
    Banking::books();
    BankStatements::format();

    $first = BankStatements::import(BankStatements::fixture('same-day-twins.csv'));
    assert($first instanceof BankStatement);
    expect($first->new_line_count)->toBe(2)
        ->and(BankStatementLine::query()->where('description', 'ATM fee')->count())->toBe(2);

    // The same lines in a file that is not byte for byte the same (a trailing blank line): the file check does not
    // catch it, the line hashes do.
    $again = BankStatements::import(BankStatements::upload(file_get_contents(base_path('tests/Fixtures/statements/same-day-twins.csv'))."\n"));
    assert($again instanceof BankStatement);
    expect($again->line_count)->toBe(2)->and($again->new_line_count)->toBe(0)
        ->and(BankStatementLine::query()->where('description', 'ATM fee')->count())->toBe(2);

    // A third identical line that day is new: it is the third of its kind.
    BankStatements::format(BankStatements::plainFormat());
    $three = BankStatements::upload(BankStatements::csv(array_fill(0, 3, ['20/11/2026', 'ATM fee', '', '20.00', ''])));
    $third = BankStatements::import($three, BankStatements::balances(5000, 4940), overlapConfirmed: true);
    assert($third instanceof BankStatement);
    expect($third->new_line_count)->toBe(1)
        ->and(BankStatementLine::query()->where('description', 'ATM fee')->count())->toBe(3);
});

it('a file with the wrong columns is refused with the row and the reason, and nothing is imported', function (): void {
    Banking::books();
    BankStatements::format();

    [$key, $message] = siRefusal(fn () => BankStatements::import(BankStatements::fixture('wrong-columns.csv')));
    expect($key)->toBe('file|banking.statement.refused')
        ->and($message)->toBe('The file cannot be imported. Row 3: The column Txn Date is not in this row. Check the statement format.')
        ->and(BankStatement::query()->count())->toBe(0)
        ->and(StoredFile::query()->count())->toBe(0);
});

it('refuses a line it cannot read, naming the row and the column and never the cell, and imports none of the file', function (string $line, string $message): void {
    Banking::books();
    BankStatements::format(BankStatements::plainFormat());
    $csv = BankStatements::csv([['01/11/2026', 'Fee deposit', 'FT-1', '', '100.00'], explode('|', $line)]);

    expect(siRefusal(fn () => BankStatements::import(BankStatements::upload($csv), BankStatements::balances(0, 100)))[1])->toBe('The file cannot be imported. Row 3: '.$message)
        ->and(BankStatementLine::query()->count())->toBe(0);
})->with([
    'a date that rolls over' => ['31/02/2026|Fee deposit|FT-2||100.00', 'The date in column A is not written like 31/01/2026.'],
    'a date in another format' => ['2026-11-02|Fee deposit|FT-2||100.00', 'The date in column A is not written like 31/01/2026.'],
    'no date' => ['|Fee deposit|FT-2||100.00', 'The date in column A is empty.'],
    'text in an amount' => ['02/11/2026|Fee deposit|FT-2||one hundred', 'The amount in column E is not an amount with at most two decimals.'],
    'three decimals' => ['02/11/2026|Fee deposit|FT-2||100.005', 'The amount in column E is not an amount with at most two decimals.'],
    'a formula as text in a CSV amount' => ['02/11/2026|Fee deposit|FT-2||=1+1', 'The amount in column E is not an amount with at most two decimals.'],
    'a sign in an unsigned column' => ['02/11/2026|Fee deposit|FT-2||-100.00', 'The amount in column E has a sign. This column takes amounts without one.'],
    'both amounts' => ['02/11/2026|Fee deposit|FT-2|5.00|100.00', 'The line has both money in and money out.'],
    'neither amount' => ['02/11/2026|Fee deposit|FT-2||', 'The line has no amount of money in or money out.'],
    'zero in both' => ['02/11/2026|Fee deposit|FT-2|0.00|0', 'The line has no amount of money in or money out.'],
]);

it('reads Indian grouping, a description that begins with = in a CSV, and a reference of only dashes as none', function (): void {
    Banking::books();
    BankStatements::format(BankStatements::plainFormat());
    $csv = BankStatements::csv([['02/11/2026', '=Fees for Class 5', '--', '', '1,23,456.78']]);

    $statement = BankStatements::import(BankStatements::upload($csv), BankStatements::balances(0, Money::chhetrum(12345678)));
    assert($statement instanceof BankStatement);
    $line = BankStatementLine::query()->sole();
    expect($line->money_in_amount)->toEqual(Money::chhetrum(12345678))
        ->and($line->description)->toBe('=Fees for Class 5')
        ->and($line->reference)->toBe('--')
        ->and($line->reference_key)->toBeNull();
});

it('a formula cell is read as its saved result', function (): void {
    Banking::books();
    BankStatements::format();

    $statement = BankStatements::import(BankStatements::fixture('formula.xlsx'));
    assert($statement instanceof BankStatement);
    $line = BankStatementLine::query()->sole();
    expect($line->money_in_amount)->toEqual(Money::ngultrum(2500))
        ->and($line->balance_amount)->toEqual(Money::ngultrum(13700))
        ->and($statement->closing_balance_amount)->toEqual(Money::ngultrum(13700));
});

it('refuses a formula cell saved with no result', function (): void {
    Banking::books();
    BankStatements::format();
    // The fixture as openspout writes it, with no results saved beside the formulas.
    $path = tempnam(sys_get_temp_dir(), 'formula-').'.xlsx';
    $writer = new Writer;
    $writer->openToFile($path);
    foreach ([['Opening balance', 11200], ['Closing balance', 13700], ['Txn Date', 'Description', 'Reference', 'Withdrawal', 'Deposit', 'Balance'], ['26/11/2026', 'Fee deposit', 'FT-3001', null, '=2000+500', 13700]] as $row) {
        $writer->addRow(Row::fromValues($row));
    }
    $writer->close();

    expect(siRefusal(fn () => BankStatements::import(BankStatements::upload((string) file_get_contents($path), 'formula.xlsx')))[1])
        ->toBe('The file cannot be imported. Row 4: The cell in column E is a formula with no saved value. Open the file in Excel, save it, and upload it again.');
    @unlink($path);
});

it('an empty file is refused', function (): void {
    Banking::books();
    BankStatements::format();

    expect(siRefusal(fn () => BankStatements::import(BankStatements::fixture('empty.csv')))[1])->toBe('The file cannot be imported. The file has no statement lines.')
        ->and(siRefusal(fn () => BankStatements::import(BankStatements::upload('')))[0])->toBe('file|files.type_not_allowed')
        ->and(BankStatement::query()->count())->toBe(0);
});

it('refuses a statement of more than 5,000 lines, and a file over the upload limit', function (): void {
    Banking::books();
    BankStatements::format(BankStatements::plainFormat());
    $lines = array_fill(0, 5001, ['02/11/2026', 'Fee deposit', '', '', '1.00']);

    expect(siRefusal(fn () => BankStatements::import(BankStatements::upload(BankStatements::csv($lines)), BankStatements::balances(0, 5001)))[1])
        ->toBe('The file cannot be imported. Row 5002: The statement has more than 5000 lines. Split it into smaller periods.');

    config(['files.max_upload_bytes' => 100]);
    expect(siRefusal(fn () => BankStatements::import(BankStatements::fixture('plain.csv')))[0])->toBe('file|files.too_large');
});

it('a signed amount column is split into money in and money out', function (): void {
    Banking::books();
    BankStatements::format([...BankStatements::plainFormat(), 'money_in' => '', 'money_out' => '', 'amount' => 'Amount', 'cr_dr' => true]);
    $csv = BankStatements::csv([
        ['02/11/2026', 'Fee deposit', 'FT-1', '1,500.00'],
        ['03/11/2026', 'Service charge', '', '-150.00'],
        ['04/11/2026', 'Cheque paid', 'CHQ 1', '200.00 Dr'],
        ['05/11/2026', 'Interest', '', '12.50Cr'],
    ], 'Txn Date,Description,Reference,Amount');

    BankStatements::import(BankStatements::upload($csv), BankStatements::balances(0, Money::chhetrum(116250)));
    $lines = BankStatementLine::query()->orderBy('line_no')->get();
    expect($lines->map(fn (BankStatementLine $l): array => [$l->money_in_amount->chhetrum, $l->money_out_amount->chhetrum])->all())
        ->toBe([[150000, 0], [0, 15000], [0, 20000], [1250, 0]]);
});

it('takes Cr and Dr only when the format says so', function (): void {
    Banking::books();
    BankStatements::format([...BankStatements::plainFormat(), 'money_in' => '', 'money_out' => '', 'amount' => 'Amount']);
    $csv = BankStatements::csv([['02/11/2026', 'Fee deposit', 'FT-1', '1,500.00 Cr']], 'Txn Date,Description,Reference,Amount');

    expect(siRefusal(fn () => BankStatements::import(BankStatements::upload($csv), BankStatements::balances(0, 1500)))[1])
        ->toBe('The file cannot be imported. Row 2: The amount in column D is not an amount with at most two decimals.');
});

it('an overdrawn opening balance is carried as overdrawn', function (): void {
    Banking::books();
    // Typed balances: overdrawn by Nu. 500, Nu. 1,000 in, Nu. 500 in credit.
    BankStatements::format(BankStatements::plainFormat());
    $csv = BankStatements::csv([['02/11/2026', 'Fee deposit', 'FT-1', '', '1,000.00']]);
    $statement = BankStatements::import(BankStatements::upload($csv), BankStatements::balances(-500, 500));
    assert($statement instanceof BankStatement);
    expect($statement->opening_balance_amount)->toEqual(Money::ngultrum(500))
        ->and($statement->opening_sign)->toBe(BalanceSign::Overdrawn)
        ->and($statement->closing_sign)->toBe(BalanceSign::Credit);

    // Typed as in credit, the same lines do not add up.
    expect(siRefusal(fn () => BankStatements::import(BankStatements::upload($csv."\n"), BankStatements::balances(500, 500)))[0])->toBe('file|banking.statement.balance_mismatch');

    // Read from the file with Dr: the running balance below nothing is kept with its sign.
    BankStatements::format(['cr_dr' => true]);
    $content = "Opening balance,800.00 Dr\nClosing balance,200.00 Cr\nTxn Date,Description,Reference,Withdrawal,Deposit,Balance\n"
        ."06/11/2026,Fee deposit,FT-7,,600.00,200.00 Dr\n07/11/2026,Fee deposit,FT-8,,400.00,200.00 Cr\n";
    $statement = BankStatements::import(BankStatements::upload($content));
    assert($statement instanceof BankStatement);
    $first = BankStatementLine::query()->where('bank_statement_id', $statement->id)->where('line_no', 1)->sole();
    expect($statement->opening_sign)->toBe(BalanceSign::Overdrawn)
        ->and($statement->opening_balance_amount)->toEqual(Money::ngultrum(800))
        ->and($first->balance_amount)->toEqual(Money::ngultrum(200))
        ->and($first->balance_sign)->toBe(BalanceSign::Overdrawn);
});

it('asks for the balances when the format reads none', function (): void {
    Banking::books();
    BankStatements::format(BankStatements::plainFormat());
    $csv = BankStatements::csv([['02/11/2026', 'Fee deposit', 'FT-1', '', '1,000.00']]);

    expect(siRefusal(fn () => BankStatements::import(BankStatements::upload($csv)))[0])->toBe('opening|banking.statement.balances_required');
});

it('only the accountant may import', function (Role $role): void {
    [$school] = Banking::books();
    BankStatements::format();
    $bank = BankStatements::bank();
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, $role));

    expect(fn () => app(ImportStatement::class)->handle($bank, BankStatements::fixture('plain.csv'), null))->toThrow(AuthorizationException::class)
        ->and(fn () => app(ImportStatement::class)->preview($bank, BankStatements::fixture('plain.csv'), null))->toThrow(AuthorizationException::class);
    expect(BankStatement::query()->count())->toBe(0);
})->with([Role::Principal, Role::SchoolAdmin, Role::Support, Role::Facilitator]);

it('a file over 500 lines is imported by the job from the stored file', function (): void {
    Banking::books();
    BankStatements::format(BankStatements::plainFormat());
    Queue::fake();
    $lines = [];
    for ($i = 0; $i < 501; $i++) {
        $lines[] = [sprintf('%02d/11/2026', $i % 28 + 1), 'Fee deposit '.$i, 'FT-'.$i, '', '1.00'];
    }
    $file = BankStatements::upload(BankStatements::csv($lines));

    $import = BankStatements::import($file, BankStatements::balances(0, 501));
    expect($import)->toBeInstanceOf(BankStatementImport::class);
    assert($import instanceof BankStatementImport);
    expect($import->status)->toBe(StatementImportStatus::Queued)
        ->and(BankStatement::query()->count())->toBe(0);
    Queue::assertPushedOn('imports', ImportBankStatementJob::class, fn (ImportBankStatementJob $job): bool => $job->importId === $import->id);
    // The same file again while it waits is refused.
    expect(siRefusal(fn () => BankStatements::import(BankStatements::upload(BankStatements::csv($lines)), BankStatements::balances(0, 501)))[0])->toBe('file|banking.statement.duplicate_file');

    // The upload is gone: the job reads the stored file.
    @unlink($file->getRealPath() ?: $file->getPathname());
    Event::fake([StatementImported::class]);
    app()->call([new ImportBankStatementJob($import->id), 'handle']);

    $import->refresh();
    $statement = BankStatement::query()->sole();
    expect($import->status)->toBe(StatementImportStatus::Imported)
        ->and($import->bank_statement_id)->toBe($statement->id)
        ->and($statement->file_id)->toBe($import->file_id)
        ->and($statement->line_count)->toBe(501)
        ->and(BankStatementLine::query()->count())->toBe(501);
    Event::assertDispatchedTimes(StatementImported::class, 1);

    // Run again (a retry after a crash): nothing is imported twice.
    app()->call([new ImportBankStatementJob($import->id), 'handle']);
    $import->forceFill(['status' => StatementImportStatus::Queued, 'bank_statement_id' => null])->save();
    app()->call([new ImportBankStatementJob($import->id), 'handle']);
    expect(BankStatement::query()->count())->toBe(1)
        ->and(BankStatementLine::query()->count())->toBe(501)
        ->and($import->refresh()->status)->toBe(StatementImportStatus::Imported);
});

it('a job refused by the file tells the person who imported it why, and one that dies says it stopped', function (): void {
    [$school] = Banking::books();
    BankStatements::format(BankStatements::plainFormat());
    Queue::fake();
    $lines = array_fill(0, 501, ['02/11/2026', 'Fee deposit', '', '', '1.00']);
    $import = BankStatements::import(BankStatements::upload(BankStatements::csv($lines)), BankStatements::balances(0, 501));
    assert($import instanceof BankStatementImport);

    // The format changed meanwhile: the stored file no longer reads.
    BankStatements::format([...BankStatements::plainFormat(), 'date' => 'Value Date']);
    app()->call([new ImportBankStatementJob($import->id), 'handle']);
    expect($import->refresh()->status)->toBe(StatementImportStatus::Failed)
        ->and($import->errors)->toBe([1 => ['The column Value Date is not in this row. Check the statement format.']])
        ->and(BankStatement::query()->count())->toBe(0);

    // A second waiting import whose worker dies: failed() runs in the job's school and marks it stopped.
    BankStatements::format(BankStatements::plainFormat());
    $other = BankStatements::import(BankStatements::upload(BankStatements::csv($lines)."\n"), BankStatements::balances(0, 501));
    assert($other instanceof BankStatementImport);
    $job = new ImportBankStatementJob($other->id);
    app(CurrentSchool::class)->clear();
    $job->failed(new RuntimeException('killed'));
    app(CurrentSchool::class)->set($school);
    expect($other->refresh()->status)->toBe(StatementImportStatus::Failed)
        ->and($other->errors)->toBe([0 => ['The import stopped before it finished. Upload the file again.']]);
});

it('the matcher hook is called once with the statement after an import in the request', function (): void {
    Banking::books();
    BankStatements::format();
    Event::fake([StatementImported::class]);

    $statement = BankStatements::import(BankStatements::fixture('plain.csv'));
    Event::assertDispatchedTimes(StatementImported::class, 1);
    Event::assertDispatched(StatementImported::class, fn (StatementImported $event): bool => $event->statement->is($statement));

    // A refused import calls it not at all.
    rescue(fn () => BankStatements::import(BankStatements::fixture('plain.csv')), report: false);
    Event::assertDispatchedTimes(StatementImported::class, 1);
});

it('a bank account with an imported statement is in use', function (): void {
    Banking::books();
    BankStatements::format();
    $usage = new BankingAccountUsage;
    expect($usage->usesAccount(LedgerChart::account('1100')->id))->toBeFalse();

    BankStatements::import(BankStatements::fixture('plain.csv'));
    expect($usage->usesAccount(LedgerChart::account('1100')->id))->toBeTrue()
        ->and($usage->usesAccount(LedgerChart::account('1010')->id))->toBeFalse();
});

it('an imported statement and its lines cannot be changed or removed', function (): void {
    Banking::books();
    BankStatements::format();
    $statement = BankStatements::import(BankStatements::fixture('plain.csv'));
    assert($statement instanceof BankStatement);

    expect(fn () => DB::transaction(fn () => DB::table('bank_statements')->where('id', $statement->id)->update(['line_count' => 9])))->toThrow(QueryException::class)
        ->and(fn () => DB::transaction(fn () => DB::table('bank_statement_lines')->where('bank_statement_id', $statement->id)->update(['description' => 'x'])))->toThrow(QueryException::class)
        ->and(fn () => DB::transaction(fn () => DB::table('bank_statement_lines')->where('bank_statement_id', $statement->id)->delete()))->toThrow(QueryException::class)
        ->and(fn () => DB::transaction(fn () => DB::table('bank_statements')->where('id', $statement->id)->delete()))->toThrow(QueryException::class);
});

it("Fees' bank reference keys are unchanged now that they come from ReferenceKey", function (string $typed, string $key): void {
    expect(BankRefKey::normalise($typed))->toBe($key)
        ->and(ReferenceKey::of($typed) ?? '')->toBe($key);
})->with([
    ['ab 12-34', 'AB1234'],
    ['  ft-12 345  ', 'FT12345'],
    ['MBOB–778', 'MBOB778'],
    ["x\ty", 'XY'],
    ['--', ''],
    ['', ''],
]);

it('the job runs from a worker with nobody signed in, as the person who imported, and the audit names them', function (): void {
    [$school, $accountant] = Banking::books();
    BankStatements::format(BankStatements::plainFormat());
    config(['queue.default' => 'database']);
    $import = BankStatements::import(BankStatements::upload(BankStatements::csv(array_fill(0, 501, ['02/11/2026', 'Fee deposit', '', '', '1.00']))), BankStatements::balances(0, 501));
    assert($import instanceof BankStatementImport);

    Auth::guard('web')->forgetUser();
    app()->forgetInstance(AccessContext::class);
    app(CurrentSchool::class)->clear();
    expect(Artisan::call('queue:work', ['connection' => 'database', '--queue' => 'imports', '--once' => true, '--tries' => 1]))->toBe(0);

    app(CurrentSchool::class)->set($school);
    $statement = BankStatement::query()->sole();
    $audit = AuditEvent::query()->where('action', ImportStatement::AUDIT)->sole();
    expect($import->refresh()->status)->toBe(StatementImportStatus::Imported)
        ->and($statement->imported_by_user_id)->toBe($accountant->id)
        ->and($statement->line_count)->toBe(501)
        ->and($audit->after['imported_by_user_id'] ?? null)->toBe($accountant->id)
        ->and($audit->via)->toBe(AuditVia::Job);
});

it('the job refuses to import for someone who may no longer import statements', function (): void {
    [$school] = Banking::books();
    BankStatements::format(BankStatements::plainFormat());
    Queue::fake();
    $import = BankStatements::import(BankStatements::upload(BankStatements::csv(array_fill(0, 501, ['02/11/2026', 'Fee deposit', '', '', '1.00']))), BankStatements::balances(0, 501));
    assert($import instanceof BankStatementImport);
    // Uploaded, as far as the job can tell, by a principal (who may not import).
    $import->forceFill(['uploaded_by_user_id' => ActsInSchool::userWithRole($school, Role::Principal)->id])->save();

    app()->call([new ImportBankStatementJob($import->id), 'handle']);
    expect($import->refresh()->status)->toBe(StatementImportStatus::Failed)
        ->and($import->errors)->toBe([0 => ['The person who uploaded it may no longer import statements.']])
        ->and(BankStatement::query()->count())->toBe(0);
});

it('reads a text cell that begins with = as text in a workbook with no formula', function (): void {
    Banking::books();
    BankStatements::format();
    // openspout writes "=..." as a formula, so the text is written as XNOTE and turned into =NOTE in the sheet XML.
    $path = tempnam(sys_get_temp_dir(), 'text-').'.xlsx';
    $writer = new Writer;
    $writer->openToFile($path);
    foreach ([['Opening balance', 100], ['Closing balance', 150], ['Txn Date', 'Description', 'Reference', 'Withdrawal', 'Deposit', 'Balance'], ['02/11/2026', 'XNOTE from the bank', null, null, 50, 150]] as $row) {
        $writer->addRow(Row::fromValues($row));
    }
    $writer->close();
    $zip = new ZipArchive;
    $zip->open($path);
    $zip->addFromString('xl/worksheets/sheet1.xml', str_replace('XNOTE', '=NOTE', (string) $zip->getFromName('xl/worksheets/sheet1.xml')));
    $zip->close();

    BankStatements::import(BankStatements::upload((string) file_get_contents($path), 'text.xlsx'));
    expect(BankStatementLine::query()->sole()->description)->toBe('=NOTE from the bank');
    @unlink($path);
});

/**
 * A workbook in the fixtures' layout: the two balance rows, the header, then $lines; as written by openspout.
 *
 * @param  list<list<string|int|float|null>|Row>  $lines
 */
function siWorkbook(array $lines, int|float|string $opening = 100, int|float|string $closing = 150): string
{
    $path = tempnam(sys_get_temp_dir(), 'si-').'.xlsx';
    $writer = new Writer;
    $writer->openToFile($path);
    foreach ([['Opening balance', $opening], ['Closing balance', $closing], ['Txn Date', 'Description', 'Reference', 'Withdrawal', 'Deposit', 'Balance'], ...$lines] as $row) {
        $writer->addRow($row instanceof Row ? $row : Row::fromValues($row));
    }
    $writer->close();

    return $path;
}

/** Replaces $from by $to in the first sheet's XML of the workbook at $path. */
function siRewrite(string $path, string $from, string $to): void
{
    $zip = new ZipArchive;
    $zip->open($path);
    $zip->addFromString('xl/worksheets/sheet1.xml', str_replace($from, $to, (string) $zip->getFromName('xl/worksheets/sheet1.xml')));
    $zip->close();
}

it('flags new lines dated inside a period already imported, and imports them only once they are confirmed (review I2)', function (): void {
    Banking::books();
    // November imported with no Reference column mapped.
    BankStatements::format(['reference' => '']);
    BankStatements::import(BankStatements::fixture('plain.csv'));

    // Then the column is mapped: the cheque of 10 November now reads with its reference, so it looks new.
    BankStatements::format();
    $preview = app(ImportStatement::class)->preview(BankStatements::bank(), BankStatements::fixture('overlap.csv'), null);
    expect($preview['known_lines'])->toBe([false, true, false, false])
        ->and($preview['new'])->toBe(3)
        ->and($preview['overlap'])->toBe(1);

    expect(siRefusal(fn () => BankStatements::import(BankStatements::fixture('overlap.csv')))[0])->toBe('file|banking.statement.overlap_unconfirmed')
        ->and(BankStatement::query()->count())->toBe(1);
    $statement = BankStatements::import(BankStatements::fixture('overlap.csv'), overlapConfirmed: true);
    assert($statement instanceof BankStatement);
    expect($statement->new_line_count)->toBe(3);
});

it('knows a line already imported however its description is spaced or cased (review I2)', function (): void {
    Banking::books();
    BankStatements::format();
    BankStatements::import(BankStatements::fixture('plain.csv'));

    $respaced = str_replace(['Fee deposit', 'Cheque paid'], ['FEE  deposit ', 'cheque Paid'], (string) file_get_contents(base_path('tests/Fixtures/statements/overlap.csv')));
    $preview = app(ImportStatement::class)->preview(BankStatements::bank(), BankStatements::upload($respaced), null);
    expect($preview['known_lines'])->toBe([true, true, false, false])
        ->and($preview['overlap'])->toBe(0);
});

it('a background import carries the tick, and its job refuses lines that came to overlap meanwhile', function (): void {
    Banking::books();
    BankStatements::format(BankStatements::plainFormat());
    Queue::fake();
    $lines = array_fill(0, 501, ['10/11/2026', 'Fee deposit', '', '', '1.00']);

    // Waiting, with nothing imported before it: no tick needed.
    $waiting = BankStatements::import(BankStatements::upload(BankStatements::csv($lines)), BankStatements::balances(0, 501));
    assert($waiting instanceof BankStatementImport);
    expect($waiting->overlap_confirmed)->toBeFalse();
    // Meanwhile a statement covering 10 November is imported: the waiting lines are now inside its period.
    BankStatements::import(BankStatements::upload(BankStatements::csv([['09/11/2026', 'Service charge', '', '5.00', ''], ['11/11/2026', 'Service charge', '', '5.00', '']])), BankStatements::balances(100, 90));

    app()->call([new ImportBankStatementJob($waiting->id), 'handle']);
    expect($waiting->refresh()->status)->toBe(StatementImportStatus::Failed)
        ->and($waiting->errors)->toBe([0 => [__('banking.statement.overlap_unconfirmed', ['count' => '501'])]]);

    // Confirmed on the form, the tick travels with the import and the job imports.
    $confirmed = BankStatements::import(BankStatements::upload(BankStatements::csv($lines)."\n"), BankStatements::balances(0, 501), overlapConfirmed: true);
    assert($confirmed instanceof BankStatementImport);
    expect($confirmed->overlap_confirmed)->toBeTrue();
    app()->call([new ImportBankStatementJob($confirmed->id), 'handle']);
    expect($confirmed->refresh()->status)->toBe(StatementImportStatus::Imported);
});

it('refuses a cell typed as a date outside 2000 to 2100 (review M3)', function (): void {
    Banking::books();
    BankStatements::format();
    $date = Cell::fromValue(new DateTimeImmutable('1926-11-02'), (new Style)->withFormat('dd/mm/yyyy'));
    $path = siWorkbook([new Row([$date, ...array_map(Cell::fromValue(...), ['Fee deposit', 'FT-1', null, 50, 150])])]);

    expect(siRefusal(fn () => BankStatements::import(BankStatements::upload((string) file_get_contents($path), 's.xlsx')))[1])
        ->toBe('The file cannot be imported. Row 4: The date in column A is not between 2000 and 2100.');
    @unlink($path);
});

it('reads an Excel number from its text as stored, never through a float (review M4)', function (): void {
    Banking::books();
    BankStatements::format();
    $path = siWorkbook([['02/11/2026', 'Fee deposit', 'FT-1', null, 50.5, 150.5]], closing: 150.5);
    // A real third decimal, as stored.
    siRewrite($path, '<v>50.5</v>', '<v>50.567</v>');

    expect(siRefusal(fn () => BankStatements::import(BankStatements::upload((string) file_get_contents($path), 's.xlsx')))[1])
        ->toBe('The file cannot be imported. Row 4: The amount in column E is not an amount with at most two decimals.');
    @unlink($path);
});

it('refuses text beginning with = in a workbook that holds formulas, and ignores a formula on another sheet (review M2)', function (): void {
    Banking::books();
    BankStatements::format();

    // A formula with its result in the balance, and a description typed as =NOTE: the two cannot be told apart.
    $path = siWorkbook([['02/11/2026', 'XNOTE from the bank', null, null, 50, '=B1+E4']]);
    XlsxFormulas::cacheResults($path, [150]);
    siRewrite($path, 'XNOTE', '=NOTE');
    expect(siRefusal(fn () => BankStatements::import(BankStatements::upload((string) file_get_contents($path), 's.xlsx')))[1])
        ->toBe('The file cannot be imported. Row 4: The cell in column B is a formula with no saved value. Open the file in Excel, save it, and upload it again.');

    // A summary on a second sheet with a formula saved with no result: the statement on the first sheet imports.
    $second = tempnam(sys_get_temp_dir(), 'si-').'.xlsx';
    $writer = new Writer;
    $writer->openToFile($second);
    foreach ([['Opening balance', 100], ['Closing balance', 150], ['Txn Date', 'Description', 'Reference', 'Withdrawal', 'Deposit', 'Balance'], ['02/11/2026', '=NOTE kept as text?', null, null, 50, 150]] as $row) {
        $writer->addRow(Row::fromValues($row));
    }
    $writer->addNewSheetAndMakeItCurrent();
    $writer->addRow(Row::fromValues(['Total', '=SUM(A1:A9)']));
    $writer->close();
    // openspout wrote the description as a formula; make it text again, as Excel keeps a typed =.
    $zip = new ZipArchive;
    $zip->open($second);
    $zip->addFromString('xl/worksheets/sheet1.xml', (string) preg_replace('#<c r="B4"([^>]*)><f>NOTE kept as text\?</f></c>#', '<c r="B4" t="inlineStr"><is><t>=NOTE kept as text?</t></is></c>', (string) $zip->getFromName('xl/worksheets/sheet1.xml')));
    $zip->close();

    BankStatements::import(BankStatements::upload((string) file_get_contents($second), 's.xlsx'));
    expect(BankStatementLine::query()->sole()->description)->toBe('=NOTE kept as text?');
    @unlink($path);
    @unlink($second);
});

it('refuses a running balance formula saved with no result beside a very large cell (review I1)', function (): void {
    Banking::books();
    BankStatements::format();
    $path = siWorkbook([['02/11/2026', 'Fee deposit', 'FT-1', null, 50, '=B1+E4']]);
    $zip = new ZipArchive;
    $zip->open($path);
    $xml = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
    // An unmapped header cell of 4 MB of text, beside the formula with no saved result.
    $zip->addFromString('xl/worksheets/sheet1.xml', str_replace('<t>Balance</t></is></c>', '<t>Balance</t></is></c><c r="G3" t="inlineStr"><is><t>'.str_repeat('N', 4 * 1024 * 1024).'</t></is></c>', $xml));
    $zip->close();

    expect(siRefusal(fn () => BankStatements::import(BankStatements::upload((string) file_get_contents($path), 's.xlsx')))[1])
        ->toBe('The file cannot be imported. Row 4: The cell in column F is a formula with no saved value. Open the file in Excel, save it, and upload it again.')
        ->and(BankStatementLine::query()->count())->toBe(0);
    @unlink($path);
});

it('refuses a running balance that stops adding up, at its row (review M5)', function (): void {
    Banking::books();
    BankStatements::format();
    // The closing balance agrees with the opening and the lines, but the second line's printed balance does not.
    $content = "Opening balance,100.00\nClosing balance,130.00\nTxn Date,Description,Reference,Withdrawal,Deposit,Balance\n"
        ."02/11/2026,Fee deposit,FT-1,,50.00,150.00\n03/11/2026,Service charge,,20.00,,140.00\n";

    expect(siRefusal(fn () => BankStatements::import(BankStatements::upload($content))))
        ->toBe(['file|banking.statement.balance_mismatch_at', 'The balance printed on row 5 does not follow from the line before it. Check the file and the statement format.']);
});

it('runs a queued import only through the Action, which checks the permission itself (review M6)', function (): void {
    $public = array_map(fn (ReflectionMethod $m): string => $m->getName(), (new ReflectionClass(ImportStatement::class))->getMethods(ReflectionMethod::IS_PUBLIC));
    sort($public);

    expect($public)->toBe(['__construct', 'handle', 'preview', 'runQueued']);
});

it('lets the person who imported dismiss a refused background import, and no one else (review M10)', function (): void {
    [$school, $accountant] = Banking::books();
    BankStatements::format(BankStatements::plainFormat());
    $failed = BankStatementImport::factory()->create(['uploaded_by_user_id' => $accountant->id, 'status' => StatementImportStatus::Failed, 'errors' => [0 => ['Refused.']], 'bank_account_id' => BankStatements::bank()->id]);
    $queued = BankStatementImport::factory()->create(['uploaded_by_user_id' => $accountant->id, 'status' => StatementImportStatus::Queued, 'bank_account_id' => BankStatements::bank()->id]);

    expect(siRefusal(fn () => app(DismissStatementImport::class)->handle($queued))[0])->toBe('import|banking.statement.import.not_dismissable');

    $other = ActsInSchool::userWithRole($school, Role::Accountant);
    ActsInSchool::signedIn($school, $other);
    expect(siRefusal(fn () => app(DismissStatementImport::class)->handle($failed))[0])->toBe('import|banking.statement.import.not_dismissable');

    ActsInSchool::signedIn($school, $accountant);
    app(DismissStatementImport::class)->handle($failed);
    expect($failed->refresh()->dismissed_at)->not->toBeNull();
});

it('reads Excel float noise and scientific notation as the two-decimal amount it stands for (F2 fix round 2)', function (): void {
    Banking::books();
    BankStatements::format();
    $path = siWorkbook([['02/11/2026', 'Fee deposit', 'FT-1', 0.5, 50.5, 150.5]], closing: 150.5);
    // As Excel stores a computed balance and a typed amount; and a withdrawal of 1E-7, which is nothing.
    siRewrite($path, '<v>150.5</v>', '<v>150.50000000000001</v>');
    siRewrite($path, '<v>50.5</v>', '<v>5.05E1</v>');
    siRewrite($path, '<v>0.5</v>', '<v>1E-7</v>');

    BankStatements::import(BankStatements::upload((string) file_get_contents($path), 's.xlsx'));
    $line = BankStatementLine::query()->sole();
    expect($line->money_in_amount)->toEqual(Money::chhetrum(5050))
        ->and($line->money_out_amount)->toEqual(Money::zero())
        ->and($line->balance_amount)->toEqual(Money::chhetrum(15050));
    @unlink($path);
});

it('refuses a formula whose saved result is empty, at its cell (F2 fix round 2, I-A)', function (): void {
    Banking::books();
    BankStatements::format();
    $path = siWorkbook([['02/11/2026', 'Fee deposit', 'FT-1', null, 50, '=B1+E4']]);
    XlsxFormulas::emptyResults($path);

    expect(siRefusal(fn () => BankStatements::import(BankStatements::upload((string) file_get_contents($path), 's.xlsx')))[1])
        ->toBe('The file cannot be imported. Row 4: The cell in column F is a formula with no saved value. Open the file in Excel, save it, and upload it again.')
        ->and(BankStatementLine::query()->count())->toBe(0);
    @unlink($path);
});

it('imports a statement listed newest first as the same lines as one listed oldest first (F2 fix round 2)', function (): void {
    Banking::books();
    BankStatements::format();
    $plain = (string) file_get_contents(base_path('tests/Fixtures/statements/plain.csv'));
    $rows = explode("\n", trim($plain));
    $newestFirst = implode("\n", [...array_slice($rows, 0, 3), ...array_reverse(array_slice($rows, 3))])."\n";

    $statement = BankStatements::import(BankStatements::upload($newestFirst));
    assert($statement instanceof BankStatement);
    expect($statement->period_from->toDateString())->toBe('2026-11-03')
        ->and(BankStatementLine::query()->orderBy('line_no')->pluck('description')->all())->toBe(['Fee deposit', 'Service charge', 'Cheque paid', '-REVERSAL of charge']);

    // The same lines oldest first add nothing.
    $again = BankStatements::import(BankStatements::upload($plain));
    assert($again instanceof BankStatement);
    expect($again->new_line_count)->toBe(0);
});

it('stores twin lines of a day in time order whichever order the file lists them in, and knows them again', function (): void {
    Banking::books();
    BankStatements::format();
    $oldest = "Opening balance,100.00\nClosing balance,50.00\nTxn Date,Description,Reference,Withdrawal,Deposit,Balance\n"
        ."19/11/2026,Fee deposit,FT-1,,10.00,110.00\n20/11/2026,ATM fee,,30.00,,80.00\n20/11/2026,ATM fee,,30.00,,50.00\n";
    $newest = "Opening balance,100.00\nClosing balance,50.00\nTxn Date,Description,Reference,Withdrawal,Deposit,Balance\n"
        ."20/11/2026,ATM fee,,30.00,,50.00\n20/11/2026,ATM fee,,30.00,,80.00\n19/11/2026,Fee deposit,FT-1,,10.00,110.00\n";

    BankStatements::import(BankStatements::upload($newest));
    // Stored in time order: the twin after which 80 stood is line 2, the one after which 50 stood is line 3.
    $twins = BankStatementLine::query()->where('description', 'ATM fee')->orderBy('line_no')->get();
    expect($twins->map(fn (BankStatementLine $l): array => [$l->line_no, $l->balance_amount?->chhetrum])->all())->toBe([[2, 8000], [3, 5000]]);
    $again = BankStatements::import(BankStatements::upload($oldest));
    assert($again instanceof BankStatement);
    expect($again->new_line_count)->toBe(0)
        ->and(BankStatementLine::query()->where('description', 'ATM fee')->count())->toBe(2);
});

it('refuses a running balance that adds up in neither order, at the row where oldest first stops', function (): void {
    Banking::books();
    BankStatements::format();
    $content = "Opening balance,100.00\nClosing balance,130.00\nTxn Date,Description,Reference,Withdrawal,Deposit,Balance\n"
        ."02/11/2026,Fee deposit,FT-1,,50.00,150.00\n03/11/2026,Service charge,,20.00,,140.00\n";

    expect(siRefusal(fn () => BankStatements::import(BankStatements::upload($content)))[0])->toBe('file|banking.statement.balance_mismatch_at')
        ->and(siRefusal(fn () => BankStatements::import(BankStatements::upload($content)))[1])->toContain('row 5');
});

it('takes the tick only for the file and the count it was given for (F2 fix round 2)', function (): void {
    Banking::books();
    BankStatements::format(['reference' => '']);
    BankStatements::import(BankStatements::fixture('plain.csv'));
    BankStatements::format();
    $preview = app(ImportStatement::class)->preview(BankStatements::bank(), BankStatements::fixture('overlap.csv'), null);
    expect($preview['overlap'])->toBe(1);

    $wrongCount = new OverlapConfirmation($preview['sha256'], 2);
    $wrongFile = new OverlapConfirmation(hash('sha256', 'another file'), 1);
    expect(siRefusal(fn () => BankStatements::import(BankStatements::fixture('overlap.csv'), overlapConfirmed: $wrongCount))[0])->toBe('file|banking.statement.overlap_unconfirmed')
        ->and(siRefusal(fn () => BankStatements::import(BankStatements::fixture('overlap.csv'), overlapConfirmed: $wrongFile))[0])->toBe('file|banking.statement.overlap_unconfirmed')
        ->and(BankStatement::query()->count())->toBe(1);

    BankStatements::import(BankStatements::fixture('overlap.csv'), overlapConfirmed: new OverlapConfirmation($preview['sha256'], 1));
    expect(BankStatement::query()->count())->toBe(2);
});

it('reads a description formula with a long text result, and names a number cell that is too long (F2 fix round 3, I-C)', function (): void {
    Banking::books();
    BankStatements::format();
    $long = 'Transfer from '.str_repeat('Thimphu Branch ', 12);
    $path = siWorkbook([['02/11/2026', '=A1&"x"', 'FT-1', null, 50, 150]]);
    XlsxFormulas::cacheResults($path, [$long]);
    BankStatements::import(BankStatements::upload((string) file_get_contents($path), 's.xlsx'));
    expect(BankStatementLine::query()->sole()->description)->toBe(trim($long));

    $number = siWorkbook([['03/11/2026', 'Fee deposit', 'FT-2', null, 50, 150]]);
    siRewrite($number, '<v>50</v>', '<v>'.str_repeat('5', 70).'</v>');
    expect(siRefusal(fn () => BankStatements::import(BankStatements::upload((string) file_get_contents($number), 't.xlsx')))[1])
        ->toBe('The file cannot be imported. Row 4: The number in column E is longer than any amount.');
    @unlink($path);
    @unlink($number);
});

it('refuses a statement whose dates run one way and whose running balances add up only the other way (F2 fix round 3, m3)', function (): void {
    Banking::books();
    BankStatements::format();
    // Dated oldest first, but each printed balance follows only if the lines are read newest first.
    $content = "Opening balance,100.00\nClosing balance,130.00\nTxn Date,Description,Reference,Withdrawal,Deposit,Balance\n"
        ."02/11/2026,Fee deposit,FT-1,,50.00,130.00\n03/11/2026,Service charge,,20.00,,80.00\n";

    expect(siRefusal(fn () => BankStatements::import(BankStatements::upload($content))))
        ->toBe(['file|banking.statement.order_disagrees', 'The dates run one way and the printed balances add up only the other way. Check the file and the statement format.']);
});

it('names the row where the detected order stops: newest first, the row reading from the bottom (F2 fix round 3, m4)', function (): void {
    Banking::books();
    BankStatements::format();
    // Newest first (rows 4, 5, 6 are 04, 03, 02 November). Read from the bottom: row 6 (150) follows, row 5 (140)
    // should be 130. Read oldest first, row 4 would be the first to stop.
    $content = "Opening balance,100.00\nClosing balance,120.00\nTxn Date,Description,Reference,Withdrawal,Deposit,Balance\n"
        ."04/11/2026,Service charge,,10.00,,120.00\n03/11/2026,Service charge,,20.00,,140.00\n02/11/2026,Fee deposit,FT-1,,50.00,150.00\n";

    expect(siRefusal(fn () => BankStatements::import(BankStatements::upload($content)))[1])->toContain('row 5');
});

it('warns on the preview when the opening balance is not what the statements already imported give for the day before (review minor 3)', function (): void {
    Banking::books();
    BankStatements::format(BankStatements::plainFormat());
    $preview = fn (int $opening, int $closing) => app(ImportStatement::class)->preview(BankStatements::bank(), BankStatements::upload(BankStatements::csv([['10/11/2026', 'Fee deposit', 'FT-2', '', '50.00']])), BankStatements::balances($opening, $closing));

    // Nothing imported before: nothing to compare.
    expect($preview(90, 140)['opening_differs'])->toBeNull();

    // 3 Nov: 100 in from nothing; the lines held give 100 on 9 Nov.
    BankStatements::import(BankStatements::upload(BankStatements::csv([['03/11/2026', 'Fee deposit', 'FT-1', '', '100.00']])), BankStatements::balances(0, 100));
    expect($preview(100, 150)['opening_differs'])->toBeNull();
    $differs = $preview(90, 140)['opening_differs'];
    expect($differs)->not->toBeNull()
        ->and($differs?->equals(Money::ngultrum(100)))->toBeTrue();

    // Only a warning: the statement still imports.
    expect(BankStatements::import(BankStatements::upload(BankStatements::csv([['10/11/2026', 'Fee deposit', 'FT-2', '', '50.00']])), BankStatements::balances(90, 140)))->toBeInstanceOf(BankStatement::class);
});
