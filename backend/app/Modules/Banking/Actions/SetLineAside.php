<?php

declare(strict_types=1);

namespace App\Modules\Banking\Actions;

use App\Modules\Banking\BankingPermission;
use App\Modules\Banking\Models\BankLineSetAside;
use App\Modules\Banking\Models\BankMatch;
use App\Modules\Banking\Models\BankStatementLine;
use App\Platform\Audit\AuditWriter;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Sets a statement line aside (Phase F review I-4, ruling; revisits F2's I2): a line that should not be there, a line
 * doubled by an overlapping import, which no entry will ever match and which would block every later reconciliation
 * of its bank. banking.reconcile, with a reason (`reason|banking.set_aside.reason_required`). Under the bank's details
 * row FOR UPDATE (EnsureBankAccounts::lockOne(), lock order step 5, as every matching Action, so no match is made on
 * the line meanwhile): refused while the line is set aside already (`line|banking.set_aside.already`) or has any
 * unvoided match, a proposal or a stale one included (`line|banking.set_aside.matched`: void it first). The line is
 * then out of matching, of the unmatched reads and of the figures (Queries\LinesInBooks), and listed on the unmatched
 * items report. Audited `banking.line.set_aside` with the reason. Posts nothing. VoidLineSetAside undoes it.
 */
final readonly class SetLineAside
{
    public const string AUDIT = 'banking.line.set_aside';

    public function __construct(private CurrentSchool $current, private EnsureBankAccounts $details, private AuditWriter $audit) {}

    public function handle(BankStatementLine $line, ?string $reason): BankLineSetAside
    {
        $this->current->require();
        $userId = AccessContext::require(BankingPermission::RECONCILE)->userId;
        $reason = FieldInput::requiredText($reason, new FieldError('reason', 'banking.set_aside.reason_required'), FieldInput::MAX_LONG_TEXT);

        return Transactions::run(function () use ($line, $userId, $reason): BankLineSetAside {
            $bank = $this->details->lockOne($line->bankAccount()->firstOrFail()->ledger_account_id);
            if (BankLineSetAside::query()->where('bank_statement_line_id', $line->id)->whereNull('voided_at')->exists()) {
                throw new FieldError('line', 'banking.set_aside.already');
            }
            if (BankMatch::query()->where('bank_statement_line_id', $line->id)->whereNull('voided_at')->exists()) {
                throw new FieldError('line', 'banking.set_aside.matched');
            }

            $aside = BankLineSetAside::query()->create([
                'bank_statement_line_id' => $line->id,
                'bank_account_id' => $bank->id,
                'reason' => $reason,
                'set_aside_by_user_id' => $userId,
                'set_aside_at' => now(),
            ]);
            $this->audit->record(self::AUDIT, $aside, after: $aside->auditFacts(), reason: $reason);

            return $aside;
        });
    }
}
