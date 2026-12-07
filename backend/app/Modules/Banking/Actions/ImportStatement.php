<?php

declare(strict_types=1);

namespace App\Modules\Banking\Actions;

use App\Modules\Banking\BalanceSign;
use App\Modules\Banking\BankingPermission;
use App\Modules\Banking\Events\StatementImported;
use App\Modules\Banking\Jobs\ImportBankStatementJob;
use App\Modules\Banking\Models\BankAccount;
use App\Modules\Banking\Models\BankStatement;
use App\Modules\Banking\Models\BankStatementImport;
use App\Modules\Banking\Models\BankStatementLine;
use App\Modules\Banking\Parsers\ParsedLine;
use App\Modules\Banking\Parsers\ParsedStatement;
use App\Modules\Banking\Parsers\ParserRegistry;
use App\Modules\Banking\Parsers\StatementBalances;
use App\Modules\Banking\Parsers\StatementOrder;
use App\Modules\Banking\Parsers\StatementRefused;
use App\Modules\Banking\Queries\ReconciliationReads;
use App\Modules\Banking\Queries\StatementLines;
use App\Modules\Banking\StatementImportStatus;
use App\Modules\Banking\Support\OverlapConfirmation;
use App\Modules\Banking\Support\ReadLines;
use App\Modules\Banking\Support\StatementPeriod;
use App\Modules\Ledger\Contracts\BooksSetup;
use App\Platform\Audit\AuditWriter;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\SchoolAccess;
use App\Platform\Database\Transactions;
use App\Platform\Files\FileStore;
use App\Platform\Files\Models\StoredFile;
use App\Platform\Http\FieldError;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use App\Platform\Reporting\ReportDates;
use App\Platform\Support\ReferenceKey;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use LogicException;
use RuntimeException;

/**
 * Imports a bank statement file for one bank account (design 3.10, 7.2 "Import statement", 9.1; plan F2, D44; Review
 * Focus 2 and 9). Needs banking.statement.import (the accountant's).
 *
 * The file is read with the account's saved format (its parser, ParserRegistry); a format with no balance cells takes
 * the two balances typed on the form, and is refused without them (`opening|banking.statement.balances_required`). A
 * file the reader cannot read is refused in words with its row (`file|banking.statement.refused`), never
 * half-imported; one over the upload limit or of another type by FileStore (`file|files.*`). A statement must add up:
 * the opening balance plus money in less money out is the closing balance (`file|banking.statement.balance_mismatch`),
 * and each running balance the bank printed follows from the line before it
 * (`file|banking.statement.balance_mismatch_at`, with its row).
 *
 * preview() writes nothing: the statement as read, whether it adds up, which lines are new and which were already
 * imported (by their hash, Calculation\LineHash), how many new lines are dated inside a period an earlier statement of
 * the account already covers (`overlap`: lines that look new because the format or the bank's text changed would come
 * in twice, review I2), the gap after the account's last statement, whether it starts before the books' switch-over
 * date (allowed: those lines are outside the books, LinesInBooks), and an opening balance that is not what the
 * statements already imported give for the day before (`opening_differs`, review minor 3). handle() reads the upload
 * again (a preview is for the eye only); then, under the bank's details row FOR UPDATE (EnsureBankAccounts::lockOne(), step 5, so two imports of one account
 * run one after the other): the same file already imported or waiting (`file|banking.statement.duplicate_file`), new
 * lines inside an imported period without the form's tick (`file|banking.statement.overlap_unconfirmed`); stores the
 * file (FileStore::putSheet) and imports a statement of at most IN_REQUEST_MAX lines at once, or records a larger one,
 * with the tick, for ImportBankStatementJob, which calls runQueued(). A Livewire upload's temporary copy is deleted once
 * stored (kept after a refusal, so the screen can check it again).
 *
 * The statement's period is the one the accountant confirms (Support\StatementPeriod, review I-1): its first and last
 * line dates unless an end was moved, the end later (never earlier, never after today), the start earlier (never
 * later), and an end moved later never over a day another statement already holds lines for (refuseEndOverLines());
 * refused on its field (`period_from|...`, `period_to|...`) in preview() and handle() (that last one again under the
 * bank's lock), and checked again by the job, which reads it from the waiting import.
 *
 * The write makes the statement and inserts its new lines ON CONFLICT DO NOTHING on their hash, so an overlapping
 * statement adds only its new lines and two identical genuine lines of one day both stay. Audited
 * `banking.statement.imported` with the counts; StatementImported is dispatched once it commits (F3a's matcher hook).
 */
final readonly class ImportStatement
{
    public const string AUDIT = 'banking.statement.imported';

    /** A statement of more lines than this is imported by ImportBankStatementJob, not in the request. */
    public const int IN_REQUEST_MAX = 500;

    public function __construct(
        private CurrentSchool $current,
        private FileStore $files,
        private ParserRegistry $parsers,
        private EnsureBankAccounts $details,
        private BooksSetup $books,
        private AuditWriter $audit,
        private SchoolAccess $access,
        private SchoolClock $clock,
        private ReconciliationReads $reconciliation,
    ) {}

    /**
     * @return array{statement: ParsedStatement, sha256: string, agrees: bool, order_disagrees: bool, mismatch_row: int|null, new: int, known: int, known_lines: list<bool>, overlap: int, gap: array{from: CarbonImmutable, to: CarbonImmutable}|null, before_switch_over: bool, opening_differs: Money|null}
     */
    public function preview(BankAccount $a, UploadedFile $file, ?StatementBalances $balances, ?StatementPeriod $period = null): array
    {
        $this->current->require();
        AccessContext::require(BankingPermission::STATEMENT);
        ['mime' => $mime, 'sha256' => $sha] = $this->files->checkSheet($file);
        [$statement, $mismatch, $disagrees] = $this->read($a, self::path($file), $mime, $balances);
        $firstLine = $statement->from;
        $lastLine = $statement->to;
        $statement = StatementPeriod::apply($statement, $period, $this->clock->today());
        self::refuseEndOverLines($a, $statement, $lastLine);
        $lines = new ReadLines($statement, $a);
        $agrees = self::balances($statement)->agree($statement->lines);
        // As handle() refuses: the closing balance first, then the order, then the first running balance off.
        $disagrees = $agrees && $disagrees;
        $mismatch = $agrees && ! $disagrees ? $mismatch : null;
        $switchOver = $this->books->switchOverDate();

        return [
            'statement' => $statement,
            'sha256' => $sha,
            'agrees' => $agrees && ! $disagrees && $mismatch === null,
            'order_disagrees' => $disagrees,
            'mismatch_row' => $mismatch?->row,
            'new' => count($lines->hashes) - count($lines->known),
            'known' => count($lines->known),
            'known_lines' => array_map(fn (string $hash): bool => isset($lines->known[$hash]), $lines->hashes),
            'overlap' => $lines->overlap(),
            'gap' => self::gap($a, $statement),
            'before_switch_over' => $switchOver !== null && $firstLine->lessThan($switchOver),
            'opening_differs' => $this->openingDiffers($a, $statement, $firstLine),
        ];
    }

    /**
     * $confirmed is the form's tick "these are new lines, import them", for new lines dated inside a period an earlier
     * statement already covers, tied to the file and the count the preview showed.
     */
    public function handle(BankAccount $a, UploadedFile $file, ?StatementBalances $balances, ?OverlapConfirmation $confirmed = null, ?StatementPeriod $period = null): BankStatement|BankStatementImport
    {
        $this->current->require();
        $userId = AccessContext::require(BankingPermission::STATEMENT)->userId;
        ['mime' => $mime, 'sha256' => $sha] = $this->files->checkSheet($file);
        [$statement, $mismatch, $disagrees] = $this->read($a, self::path($file), $mime, $balances);
        self::assertAdds($statement, $mismatch, $disagrees);
        $lastLine = $statement->to;
        $statement = StatementPeriod::apply($statement, $period, $this->clock->today());

        $done = Transactions::run(function () use ($a, $file, $statement, $lastLine, $sha, $userId, $confirmed): BankStatement|BankStatementImport {
            $bank = $this->details->lockOne($a->ledger_account_id);
            if ($bank->id !== $a->id) {
                throw new LogicException('The bank details row is not the one the import was asked for.');
            }
            self::refuseEndOverLines($bank, $statement, $lastLine);
            if (BankStatementImport::query()->where('bank_account_id', $bank->id)->where('file_sha256', $sha)->where('status', StatementImportStatus::Queued)->exists()) {
                throw self::duplicate();
            }
            self::refuseImported($bank, $sha);
            $lines = new ReadLines($statement, $bank);
            $overlap = self::refuseOverlap($lines, $sha, $confirmed);
            $stored = $this->files->putSheet($file, 'banking');
            if ($stored->sha256 !== $sha) {
                throw new LogicException('The stored statement is not the file that was read.');
            }

            if (count($statement->lines) <= self::IN_REQUEST_MAX) {
                return $this->write($bank, $stored, $statement, $lines, $userId);
            }

            $balances = self::balances($statement);
            $import = BankStatementImport::query()->create([
                'bank_account_id' => $bank->id,
                'file_id' => $stored->id,
                'file_sha256' => $sha,
                // The typed balances only (a format with balance cells reads its own again).
                'opening_balance_amount' => $bank->readsBalances() ? null : $balances->opening,
                'opening_sign' => $bank->readsBalances() ? null : $balances->openingSign,
                'closing_balance_amount' => $bank->readsBalances() ? null : $balances->closing,
                'closing_sign' => $bank->readsBalances() ? null : $balances->closingSign,
                'uploaded_by_user_id' => $userId,
                'status' => StatementImportStatus::Queued,
                // The tick, with the count it confirmed, travels to the job only when there was something to confirm.
                'overlap_confirmed' => $overlap > 0,
                'overlap_confirmed_count' => $overlap > 0 ? $overlap : null,
                // The period as confirmed (the lines' own dates when the accountant changed neither end).
                'period_from' => $statement->from->toDateString(),
                'period_to' => $statement->to->toDateString(),
            ]);
            ImportBankStatementJob::dispatch($import->id);

            return $import;
        });
        if ($file instanceof TemporaryUploadedFile) {
            $file->delete();
        }

        return $done;
    }

    /**
     * Imports the statement waiting as $importId (ImportBankStatementJob; the caller's transaction): only one still
     * queued; as its uploader, while they may still import statements (their access resolved afresh, so this checks
     * the permission itself), else failed; then the stored file read back (FileStore::contents) and imported in a
     * savepoint of its own: a refusal takes its writes back and fails the import with the reason, by row. Safe to run
     * again: the statement is made once per stored file, its lines once per hash.
     */
    public function runQueued(string $importId): void
    {
        Transactions::requireTransaction('ImportStatement::runQueued');
        $import = BankStatementImport::query()->whereKey($importId)->lockForUpdate()->first();
        if ($import === null || $import->status !== StatementImportStatus::Queued) {
            return;
        }

        $uploader = User::query()->find($import->uploaded_by_user_id);
        if ($uploader === null || ! $this->access->resolve($uploader, $this->current->require())->can(BankingPermission::STATEMENT)) {
            $import->fail([0 => [(string) __('banking.statement.import.not_allowed')]]);

            return;
        }

        try {
            $statement = DB::transaction(fn (): BankStatement => $this->importStored($import, $uploader->id));
        } catch (StatementRefused $refused) {
            $import->fail([$refused->row => [$refused->reason()]]);

            return;
        } catch (FieldError $refused) {
            $import->fail([0 => [$refused->message()]]);

            return;
        }

        $import->fill(['status' => StatementImportStatus::Imported, 'bank_statement_id' => $statement->id])->save();
    }

    /** The waiting import's statement, from its stored file, as $userId (checked by runQueued()). */
    private function importStored(BankStatementImport $import, string $userId): BankStatement
    {
        $bank = $this->details->lockOne(BankAccount::query()->findOrFail($import->bank_account_id)->ledger_account_id);
        $file = StoredFile::query()->findOrFail($import->file_id);
        $already = BankStatement::query()->where('file_id', $file->id)->first();
        if ($already !== null) {
            return $already;
        }

        $path = tempnam(sys_get_temp_dir(), 'statement-');
        $path = is_string($path) ? $path : throw new RuntimeException('Could not make a temporary file for the statement.');
        try {
            file_put_contents($path, $this->files->contents($file));
            [$statement, $mismatch, $disagrees] = $this->read($bank, $path, $file->mime, $import->balances(), true);
        } finally {
            @unlink($path);
        }
        self::assertAdds($statement, $mismatch, $disagrees);
        $lastLine = $statement->to;
        $statement = StatementPeriod::apply($statement, $import->period(), $this->clock->today());
        self::refuseEndOverLines($bank, $statement, $lastLine);
        self::refuseImported($bank, $file->sha256);
        $lines = new ReadLines($statement, $bank);
        self::refuseOverlap($lines, $file->sha256, $import->overlap_confirmed_count === null ? null : new OverlapConfirmation($import->file_sha256, $import->overlap_confirmed_count));

        return $this->write($bank, $file, $statement, $lines, $userId);
    }

    /**
     * Refuses a period end moved past the statement's last line ($lastLine) over a day the bank already holds lines for
     * from another statement (phase F wave C): the closing balance typed would not be that day's, and endingOn() would
     * take it as the day's statement (`period_to|banking.statement.period_to_over_lines`, naming the first such day).
     */
    private static function refuseEndOverLines(BankAccount $bank, ParsedStatement $statement, CarbonImmutable $lastLine): void
    {
        if ($statement->to->toDateString() <= $lastLine->toDateString()) {
            return;
        }
        $held = BankStatementLine::query()->where('bank_account_id', $bank->id)
            ->where('txn_date', '>', $lastLine->toDateString())->where('txn_date', '<=', $statement->to->toDateString())
            ->min('txn_date');
        if ($held !== null) {
            throw new FieldError('period_to', 'banking.statement.period_to_over_lines', ['day' => ReportDates::dayText(CarbonImmutable::parse(is_string($held) ? $held : throw new LogicException('A statement line came back without its date.')))]);
        }
    }

    /** Makes the statement of $file for $bank (its details row, held FOR UPDATE) as $userId, and adds its new lines. */
    private function write(BankAccount $bank, StoredFile $file, ParsedStatement $statement, ReadLines $lines, string $userId): BankStatement
    {
        $balances = self::balances($statement);
        $new = count($lines->hashes) - count($lines->known);
        $saved = BankStatement::query()->create([
            'bank_account_id' => $bank->id,
            'period_from' => $statement->from->toDateString(),
            'period_to' => $statement->to->toDateString(),
            'opening_balance_amount' => $balances->opening,
            'opening_sign' => $balances->openingSign,
            'closing_balance_amount' => $balances->closing,
            'closing_sign' => $balances->closingSign,
            'file_id' => $file->id,
            'file_sha256' => $file->sha256,
            'imported_by_user_id' => $userId,
            'imported_at' => now(),
            'line_count' => count($lines->hashes),
            'new_line_count' => $new,
        ]);

        $rows = [];
        foreach ($statement->lines as $i => $line) {
            if (isset($lines->known[$lines->hashes[$i]])) {
                continue;
            }
            $rows[] = [
                'bank_statement_id' => $saved->id,
                'bank_account_id' => $bank->id,
                'line_no' => $i + 1,
                'txn_date' => $line->date->toDateString(),
                'description' => $line->description,
                'reference' => $line->reference,
                'reference_key' => ReferenceKey::of($line->reference),
                'money_in_amount' => $line->in->chhetrum,
                'money_out_amount' => $line->out->chhetrum,
                'balance_amount' => $line->balance?->abs()->chhetrum,
                'balance_sign' => $line->balance === null ? null : BalanceSign::of($line->balance)->value,
                'line_hash' => $lines->hashes[$i],
            ];
        }
        if (StatementLines::insertNew($rows) !== $new) {
            throw new LogicException('A statement line was added by another import while the bank account was held.');
        }

        $this->audit->record(self::AUDIT, $saved, after: [
            'bank_account_id' => $bank->id, 'imported_by_user_id' => $userId, 'period_from' => $saved->period_from->toDateString(), 'period_to' => $saved->period_to->toDateString(),
            'line_count' => $saved->line_count, 'new_line_count' => $new, 'known_line_count' => $saved->line_count - $new, 'file_id' => $file->id,
        ]);
        StatementImported::dispatch($saved);

        return $saved;
    }

    /**
     * The statement in the file at $path as $a's format reads it, with $balances when the format reads none, its lines
     * in time order (StatementOrder: a file listed newest first is turned round), and the first line whose running
     * balance does not follow, if any, and whether the dates and the balances disagree on the order. A refusal of the reader is shown on the file field in words, with its row; $raw
     * keeps it a StatementRefused (the job reports it by row).
     *
     * @return array{ParsedStatement, ParsedLine|null, bool}
     */
    private function read(BankAccount $a, string $path, string $mime, ?StatementBalances $balances, bool $raw = false): array
    {
        try {
            $statement = $this->parsers->get($a->parser_key)->parse($path, $mime, $a->parser_options);
        } catch (StatementRefused $refused) {
            throw $raw ? $refused : new FieldError('file', 'banking.statement.refused', ['reason' => $refused->message()]);
        }
        if ($statement->balances === null) {
            $statement = $statement->withBalances($balances ?? throw new FieldError('opening', 'banking.statement.balances_required'));
        }

        return StatementOrder::of($statement);
    }

    /** The statement's balances, which read() always gives it. */
    private static function balances(ParsedStatement $statement): StatementBalances
    {
        return $statement->balances ?? throw new LogicException('A statement is read with its balances.');
    }

    private static function assertAdds(ParsedStatement $statement, ?ParsedLine $mismatch, bool $disagrees): void
    {
        if (! self::balances($statement)->agree($statement->lines)) {
            throw new FieldError('file', 'banking.statement.balance_mismatch');
        }
        if ($disagrees) {
            throw new FieldError('file', 'banking.statement.order_disagrees');
        }
        if ($mismatch !== null) {
            throw new FieldError('file', 'banking.statement.balance_mismatch_at', ['row' => (string) $mismatch->row]);
        }
    }

    /** The same file already imported for the account. */
    private static function refuseImported(BankAccount $bank, string $sha): void
    {
        if (BankStatement::query()->where('bank_account_id', $bank->id)->where('file_sha256', $sha)->exists()) {
            throw self::duplicate();
        }
    }

    private static function duplicate(): FieldError
    {
        return new FieldError('file', 'banking.statement.duplicate_file');
    }

    /**
     * New lines dated inside a period already imported, without the tick for this file and this count; how many there
     * are.
     */
    private static function refuseOverlap(ReadLines $lines, string $sha, ?OverlapConfirmation $confirmed): int
    {
        $overlap = $lines->overlap();
        if ($overlap > 0 && $confirmed?->covers($sha, $overlap) !== true) {
            throw new FieldError('file', 'banking.statement.overlap_unconfirmed', ['count' => (string) $overlap]);
        }

        return $overlap;
    }

    /**
     * The days between the account's last statement and this one, when this one starts more than a day after it ends.
     *
     * @return array{from: CarbonImmutable, to: CarbonImmutable}|null
     */
    private static function gap(BankAccount $a, ParsedStatement $statement): ?array
    {
        $last = BankStatement::query()->where('bank_account_id', $a->id)->max('period_to');
        if (! is_string($last)) {
            return null;
        }
        $after = CarbonImmutable::parse($last)->addDay();

        return $statement->from->greaterThan($after) ? ['from' => $after, 'to' => $statement->from->subDay()] : null;
    }

    /**
     * What the statements already imported for $a give as the balance at the end of the day before $firstLine (signed),
     * when $statement's opening balance is not that (review minor 3: a dropped twin, a missing day or a mistyped balance
     * shows here, at import, not weeks later as a difference); null when they agree or nothing was imported by then.
     * A warning on the preview only, never a refusal.
     */
    private function openingDiffers(BankAccount $a, ParsedStatement $statement, CarbonImmutable $firstLine): ?Money
    {
        $expected = $this->reconciliation->statementBalance($a, $firstLine->subDay());
        $balances = self::balances($statement);

        return $expected === null || $expected->equals($balances->openingSign->signed($balances->opening)) ? null : $expected;
    }

    /** The upload's path on disk. */
    private static function path(UploadedFile $file): string
    {
        return $file->getRealPath() ?: $file->getPathname();
    }
}
