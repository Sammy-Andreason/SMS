<?php

declare(strict_types=1);

namespace App\Modules\Banking\Actions;

use App\Modules\Banking\BalanceSign;
use App\Modules\Banking\BankingPermission;
use App\Modules\Banking\Calculation\LineHash;
use App\Modules\Banking\Calculation\StatementBalance;
use App\Modules\Banking\Events\StatementImported;
use App\Modules\Banking\Jobs\ImportBankStatementJob;
use App\Modules\Banking\Models\BankAccount;
use App\Modules\Banking\Models\BankStatement;
use App\Modules\Banking\Models\BankStatementImport;
use App\Modules\Banking\Parsers\ParsedStatement;
use App\Modules\Banking\Parsers\ParserRegistry;
use App\Modules\Banking\Parsers\StatementRefused;
use App\Modules\Banking\Queries\StatementLines;
use App\Modules\Banking\StatementImportStatus;
use App\Modules\Ledger\Contracts\BooksSetup;
use App\Platform\Audit\AuditWriter;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Files\FileStore;
use App\Platform\Files\Models\StoredFile;
use App\Platform\Http\FieldError;
use App\Platform\Money\Money;
use App\Platform\Support\ReferenceKey;
use App\Platform\Tenancy\CurrentSchool;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\UploadedFile;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use LogicException;
use RuntimeException;

/**
 * Imports a bank statement file for one bank account (design 3.10, 7.2 "Import statement", 9.1; plan F2, D44; Review
 * Focus 2 and 9). Needs banking.statement.import (the accountant's).
 *
 * The file is read with the account's saved format (its parser, ParserRegistry); a format with no balance cells takes
 * the two balances typed on the form ($balances: `opening`, `opening_sign`, `closing`, `closing_sign`), and is refused
 * without them (`opening|banking.statement.balances_required`). A file the reader cannot read is refused in words
 * with its row (`file|banking.statement.refused`), never half-imported; one over the upload limit or of another type
 * by FileStore (`file|files.*`).
 *
 * preview() writes nothing: the statement as read, whether it adds up, how many of its lines are new and how many
 * were already imported (an overlapping statement), the gap after the account's last statement if there is one, and
 * whether it starts before the books' switch-over date (allowed: those lines simply never match). handle() reads the
 * upload again (a preview is for the eye only) and refuses balances that do not add up
 * (`file|banking.statement.balance_mismatch`); then, under the bank's details row FOR UPDATE (EnsureBankAccounts::
 * lockOne(), step 5, so two imports of one account run one after the other), the same file already imported or
 * waiting (`file|banking.statement.duplicate_file`); stores the file (FileStore::putSheet); and imports a statement
 * of at most IN_REQUEST_MAX lines at once (write()), or records a larger one for ImportBankStatementJob on the imports
 * queue, which reads the stored file back (importStored()).
 *
 * write() makes the statement and inserts its lines ON CONFLICT DO NOTHING on their hash (Calculation\LineHash), so an
 * overlapping statement adds only its new lines and two identical genuine lines of one day both stay. Audited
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
    ) {}

    /**
     * @param  array{opening: Money, opening_sign: BalanceSign, closing: Money, closing_sign: BalanceSign}|null  $balances
     * @return array{statement: ParsedStatement, agrees: bool, new: int, known: int, gap: array{from: CarbonImmutable, to: CarbonImmutable}|null, before_switch_over: bool}
     */
    public function preview(BankAccount $a, UploadedFile $file, ?array $balances): array
    {
        $this->current->require();
        AccessContext::require(BankingPermission::STATEMENT);
        $statement = self::refusedInWords(fn (): ParsedStatement => $this->read($a, self::path($file), $this->files->sheetType($file), $balances));
        $hashes = LineHash::all($statement->lines);
        $known = count(StatementLines::known($a->id, $hashes));
        $switchOver = $this->books->switchOverDate();

        return [
            'statement' => $statement,
            'agrees' => self::agrees($statement),
            'new' => count($hashes) - $known,
            'known' => $known,
            'gap' => self::gap($a, $statement),
            'before_switch_over' => $switchOver !== null && $statement->from->lessThan($switchOver),
        ];
    }

    /**
     * @param  array{opening: Money, opening_sign: BalanceSign, closing: Money, closing_sign: BalanceSign}|null  $balances
     */
    public function handle(BankAccount $a, UploadedFile $file, ?array $balances): BankStatement|BankStatementImport
    {
        $this->current->require();
        $userId = AccessContext::require(BankingPermission::STATEMENT)->userId;
        $path = self::path($file);
        $statement = self::refusedInWords(fn (): ParsedStatement => $this->read($a, $path, $this->files->sheetType($file), $balances));
        if (! self::agrees($statement)) {
            throw new FieldError('file', 'banking.statement.balance_mismatch');
        }
        $sha = hash_file('sha256', $path) ?: throw new RuntimeException('The uploaded statement could not be read.');

        $done = Transactions::run(function () use ($a, $file, $balances, $statement, $sha, $userId): BankStatement|BankStatementImport {
            $bank = $this->details->lockOne($a->ledger_account_id);
            if ($bank->id !== $a->id) {
                throw new LogicException('The bank details row is not the one the import was asked for.');
            }
            self::refuseDuplicate($bank, $sha);
            $stored = $this->files->putSheet($file, 'banking');
            if ($stored->sha256 !== $sha) {
                throw new LogicException('The stored statement is not the file that was read.');
            }

            if (count($statement->lines) <= self::IN_REQUEST_MAX) {
                return $this->write($bank, $stored, $statement, $userId);
            }

            $import = BankStatementImport::query()->create([
                'bank_account_id' => $bank->id,
                'file_id' => $stored->id,
                'file_sha256' => $sha,
                'opening_balance_amount' => $balances === null ? null : $balances['opening']->abs(),
                'opening_sign' => $balances['opening_sign'] ?? null,
                'closing_balance_amount' => $balances === null ? null : $balances['closing']->abs(),
                'closing_sign' => $balances['closing_sign'] ?? null,
                'uploaded_by_user_id' => $userId,
                'status' => StatementImportStatus::Queued,
            ]);
            ImportBankStatementJob::dispatch($import->id);

            return $import;
        });
        // Stored now (FileStore): a Livewire upload's temporary copy of the bank's data goes. Kept after a refusal, so
        // the screen can check it again.
        if ($file instanceof TemporaryUploadedFile) {
            $file->delete();
        }

        return $done;
    }

    /**
     * Imports the statement $import waits with, from its stored file (ImportBankStatementJob), as $userId (whose
     * permission the job has checked). The caller's transaction; refusals as StatementRefused or FieldError.
     */
    public function importStored(BankStatementImport $import, string $userId): BankStatement
    {
        Transactions::requireTransaction('ImportStatement::importStored');
        $bank = BankAccount::query()->findOrFail($import->bank_account_id);
        $bank = $this->details->lockOne($bank->ledger_account_id);
        $file = StoredFile::query()->findOrFail($import->file_id);
        $already = BankStatement::query()->where('file_id', $file->id)->first();
        if ($already !== null) {
            return $already;
        }

        $path = tempnam(sys_get_temp_dir(), 'statement-');
        $path = is_string($path) ? $path : throw new RuntimeException('Could not make a temporary file for the statement.');
        try {
            file_put_contents($path, $this->files->contents($file));
            $statement = $this->read($bank, $path, $file->mime, $import->balances());
        } finally {
            @unlink($path);
        }
        if (! self::agrees($statement)) {
            throw new FieldError('file', 'banking.statement.balance_mismatch');
        }

        return $this->write($bank, $file, $statement, $userId);
    }

    /**
     * Makes the statement of $file for $bank (its details row, held FOR UPDATE by the caller) as $userId, and adds its
     * new lines. The same stored file again returns its statement (a job run twice); another file with the same bytes
     * is refused.
     */
    private function write(BankAccount $bank, StoredFile $file, ParsedStatement $statement, string $userId): BankStatement
    {
        $already = BankStatement::query()->where('file_id', $file->id)->first();
        if ($already !== null) {
            return $already;
        }
        if (BankStatement::query()->where('bank_account_id', $bank->id)->where('file_sha256', $file->sha256)->exists()) {
            throw new FieldError('file', 'banking.statement.duplicate_file');
        }
        if ($statement->opening === null || $statement->openingSign === null || $statement->closing === null || $statement->closingSign === null) {
            throw new LogicException('A statement is written with its balances.');
        }

        $hashes = LineHash::all($statement->lines);
        $known = StatementLines::known($bank->id, $hashes);
        $new = count($hashes) - count($known);

        $saved = BankStatement::query()->create([
            'bank_account_id' => $bank->id,
            'period_from' => $statement->from->toDateString(),
            'period_to' => $statement->to->toDateString(),
            'opening_balance_amount' => $statement->opening,
            'opening_sign' => $statement->openingSign,
            'closing_balance_amount' => $statement->closing,
            'closing_sign' => $statement->closingSign,
            'file_id' => $file->id,
            'file_sha256' => $file->sha256,
            'imported_by_user_id' => $userId,
            'imported_at' => now(),
            'line_count' => count($hashes),
            'new_line_count' => $new,
        ]);

        $rows = [];
        foreach ($statement->lines as $i => $line) {
            if (isset($known[$hashes[$i]])) {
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
                'line_hash' => $hashes[$i],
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
     * The statement in the file at $path as $a's format reads it, with $balances when the format reads none.
     *
     * @param  array{opening: Money, opening_sign: BalanceSign, closing: Money, closing_sign: BalanceSign}|null  $balances
     */
    private function read(BankAccount $a, string $path, string $mime, ?array $balances): ParsedStatement
    {
        $statement = $this->parsers->get($a->parser_key)->parse($path, $mime, $a->parser_options);
        if ($statement->hasBalances()) {
            return $statement;
        }
        if ($balances === null) {
            throw new FieldError('opening', 'banking.statement.balances_required');
        }

        return $statement->withBalances($balances['opening'], $balances['opening_sign'], $balances['closing'], $balances['closing_sign']);
    }

    private static function agrees(ParsedStatement $statement): bool
    {
        if ($statement->opening === null || $statement->openingSign === null || $statement->closing === null || $statement->closingSign === null) {
            throw new LogicException('A statement is checked with its balances.');
        }

        return StatementBalance::agrees($statement->opening, $statement->openingSign, $statement->lines, $statement->closing, $statement->closingSign);
    }

    /** The same file already imported for the account, or waiting for its job. */
    private static function refuseDuplicate(BankAccount $bank, string $sha): void
    {
        if (BankStatement::query()->where('bank_account_id', $bank->id)->where('file_sha256', $sha)->exists()
            || BankStatementImport::query()->where('bank_account_id', $bank->id)->where('file_sha256', $sha)->where('status', StatementImportStatus::Queued)->exists()) {
            throw new FieldError('file', 'banking.statement.duplicate_file');
        }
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

    /** The upload's path on disk. */
    private static function path(UploadedFile $file): string
    {
        return $file->getRealPath() ?: $file->getPathname();
    }

    /**
     * $read, a parser's refusal shown on the file field in words, with its row.
     *
     * @param  Closure(): ParsedStatement  $read
     */
    private static function refusedInWords(Closure $read): ParsedStatement
    {
        try {
            return $read();
        } catch (StatementRefused $refused) {
            throw new FieldError('file', 'banking.statement.refused', ['reason' => $refused->message()]);
        }
    }
}
