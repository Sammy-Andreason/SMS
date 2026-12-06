<?php

declare(strict_types=1);

namespace App\Modules\Banking\Queries;

use App\Modules\Banking\Models\BankStatementLine;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A statement's lines in bulk (plan F2; Review Focus 2). `bank_statement_lines` is insert-only, so a line already
 * imported with an earlier, overlapping statement is skipped by `ON CONFLICT DO NOTHING` on its hash (an insert-only
 * table refuses DO UPDATE; invariant b), never selected FOR UPDATE. The caller holds the bank's details row FOR UPDATE
 * (EnsureBankAccounts::lockOne), so the lines it finds already held do not change under it.
 */
final class StatementLines
{
    /** Rows per INSERT: well inside Postgres' 65,535 bound parameters (15 columns a row). */
    private const int CHUNK = 500;

    /**
     * Which of $hashes the bank account already holds.
     *
     * @param  list<string>  $hashes
     * @return array<string, true>
     */
    public static function known(string $bankAccountId, array $hashes): array
    {
        $known = [];
        foreach (array_chunk($hashes, 5000) as $chunk) {
            foreach (BankStatementLine::query()->where('bank_account_id', $bankAccountId)->whereIn('line_hash', $chunk)->get(['line_hash']) as $line) {
                $known[$line->line_hash] = true;
            }
        }

        return $known;
    }

    /**
     * Inserts $rows (each a line's columns, its money as chhetrum), skipping any whose hash the account already holds;
     * how many it inserted. The id, school and timestamps are set here (a bulk insert runs no model events).
     *
     * @param  list<array<string, mixed>>  $rows
     */
    public static function insertNew(array $rows): int
    {
        $school = app(CurrentSchool::class)->require()->id;
        $now = now();
        $inserted = 0;
        foreach (array_chunk($rows, self::CHUNK) as $chunk) {
            $inserted += DB::table('bank_statement_lines')->insertOrIgnore(array_map(fn (array $row): array => [
                'id' => (string) Str::uuid7(),
                'school_id' => $school,
                ...$row,
                'created_at' => $now,
                'updated_at' => $now,
            ], $chunk));
        }

        return $inserted;
    }
}
