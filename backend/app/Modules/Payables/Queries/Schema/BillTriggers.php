<?php

declare(strict_types=1);

namespace App\Modules\Payables\Queries\Schema;

use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Modules\Payables\BillStatus;
use App\Platform\Database\BlueprintMacros;
use App\Platform\Database\Triggers;

/**
 * The triggers of supplier bills (plan E2a, M8), installed by their migration through Platform\Database\Triggers.
 */
final class BillTriggers
{
    /** The guard of a bill's lines, and the name its refusal carries. */
    public const string LINES = 'bill_lines_open_bill';

    /** The guard of a rejected bill, and the name its refusal carries. */
    public const string REJECTED = 'bills_rejected_final';

    /**
     * Before a bill's line is written, changed or removed: its bill (the old row's and the new row's) is still a
     * `draft`. SaveBill rewrites the lines of a draft only; once it is submitted, decided or void they stay as they
     * were (the bill row itself is held by its freeze and decision triggers). The bill is read as the writer reads it
     * (under RLS) and held FOR SHARE, so a submit or an approval (FOR UPDATE on the bill) and a rewrite cannot cross.
     * A bill it cannot see (another school's) lets the row through to the foreign key and RLS.
     */
    public static function linesOfOpenBill(): void
    {
        Triggers::install('bill_lines', self::LINES, 'before insert or update or delete', "declare
                bill_status text;
            begin
                if tg_op <> 'INSERT' then
                    ".self::openCheck('old')."
                end if;
                if tg_op <> 'DELETE' then
                    ".self::openCheck('new')."
                end if;
                return case when tg_op = 'DELETE' then old else new end;
            end");
    }

    /**
     * Before a bill changes: not if it was rejected (plan M8: a rejected bill is final, corrected by a copy). The freeze
     * trigger would let a rejected row exit to `void` with its void details; a rejected bill is never voided (E2b voids
     * an approved bill, and withdraws a draft or one waiting), so this refuses every update of a rejected bill, its void
     * columns included.
     */
    public static function rejectedFinal(): void
    {
        $rejected = BillStatus::Rejected->value;

        Triggers::install('bills', self::REJECTED, 'before update', 'begin
                '.Triggers::checks([[
            "old.status = '{$rejected}'",
            self::REJECTED.': a rejected bill never changes',
        ]]).'
                return new;
            end');
    }

    /** The guard of a bill's editors, and the name its refusal carries. */
    public const string EDITORS = 'bills_editors';

    /**
     * Before a bill changes: its editors (`editor_user_ids`, every user who saved it) only grow, and not at all once it
     * is no longer a draft, so nobody drops out of its makers (Bill::makers(), the ruling on makers; as journal drafts'
     * editors). UPDATE only: a new row's makers do not rest on the list.
     */
    public static function editorsGuard(): void
    {
        $draft = BillStatus::Draft->value;

        Triggers::install('bills', self::EDITORS, 'before update', 'begin
                '.Triggers::checks([[
            "not (new.editor_user_ids @> old.editor_user_ids) or (old.status is distinct from '{$draft}' and new.editor_user_ids is distinct from old.editor_user_ids)",
            self::EDITORS.': a bill keeps every editor, and gains none once it is no longer a draft',
        ]]).'
                return new;
            end');
    }

    /** The guard of a submitted bill, and the name its refusal carries. */
    public const string SUBMITTED = 'bills_submitted_held';

    /**
     * Before a bill waiting for the principal changes: what it says stays as submitted (review m10), so the principal
     * decides what was sent: its supplier, number, dates, description, total, photo and author, and any column added to
     * bills later. Only what a decision, a withdrawal or the editors' list moves may change (the list is of what MAY
     * move, phase E fix wave: a new column is held by default); the approval and freeze triggers guard those.
     */
    public static function submittedHeld(): void
    {
        $submitted = BillStatus::Submitted->value;
        $moves = ['status', 'entry_date', 'editor_user_ids', 'submitted_by_user_id', 'submitted_at', 'decided_by_user_id', 'decided_at', 'decision', 'decision_reason', 'voided_at', 'voided_by_user_id', 'void_reason', 'updated_at'];
        $allowed = 'array['.implode(', ', array_map(BlueprintMacros::sqlLiteral(...), $moves)).']::text[]';

        Triggers::install('bills', self::SUBMITTED, 'before update', 'begin
                '.Triggers::checks([[
            "old.status = '{$submitted}' and (to_jsonb(new) - {$allowed}) is distinct from (to_jsonb(old) - {$allowed})",
            self::SUBMITTED.': a bill waiting for a decision keeps what it says',
        ]]).'
                return new;
            end');
    }

    /** The guard of the Opening balance equity line, and the name its refusal carries. */
    public const string OPENING_EQUITY = 'bill_lines_opening_equity';

    /**
     * Before a bill's line is written or changed (plan E2b, P12): a line is on Opening balance equity (the account the
     * school's `ledger.opening_equity` mapping points at) exactly when its bill is an opening bill. An opening bill is
     * what was owed at the switch-over, never an expense of these books (RecordOpeningBill); an ordinary bill is never
     * charged to opening equity. The bill and the mapping are read as the writer reads them (under RLS); a bill it
     * cannot see lets the row through to the foreign key and RLS.
     */
    public static function openingEquityLine(): void
    {
        $key = BlueprintMacros::sqlLiteral(ChartAccounts::OPENING_EQUITY);

        Triggers::install('bill_lines', self::OPENING_EQUITY, 'before insert or update', "declare
                opening boolean;
                equity uuid;
            begin
                select b.is_opening into opening from bills b where b.id = new.bill_id and b.school_id = new.school_id;
                if not found then
                    return new;
                end if;
                select m.account_id into equity from ledger_account_mappings m where m.school_id = new.school_id and m.mapping_key = {$key};
                ".Triggers::checks([[
            '(new.expense_account_id is not distinct from equity) is distinct from opening',
            self::OPENING_EQUITY.': a line is on opening balance equity exactly when its bill is an opening bill',
        ]]).'
                return new;
            end');
    }

    /** The guard of a bill's opening flag, and the name its refusal carries. */
    public const string OPENING_FIXED = 'bills_opening_fixed';

    /**
     * Before a bill changes: whether it is an opening bill (`is_opening`) is fixed when it is written (plan E2b), so a
     * draft's lines, checked against it as they are written (openingEquityLine), never come to disagree with it.
     */
    public static function openingFixed(): void
    {
        Triggers::install('bills', self::OPENING_FIXED, 'before update', 'begin
                '.Triggers::checks([[
            'new.is_opening is distinct from old.is_opening',
            self::OPENING_FIXED.': a bill is an opening bill or not from the day it is written',
        ]]).'
                return new;
            end');
    }

    /** The guard of a bill's decision on its way to void, and the name its refusal carries. */
    public const string VOID_KEEPS_DECISION = 'bills_void_keeps_decision';

    /**
     * Before a bill changes: a move to `void` leaves its decision as it was (review m6). An approved bill keeps its
     * approval (bills_decided holds it anyway); a draft or a bill waiting is withdrawn with no decision and no entry
     * date, so nothing can pass for "approved, then voided" without having been approved (and posted) first.
     */
    public static function voidKeepsDecision(): void
    {
        $void = BillStatus::Void->value;
        $decision = ['decision', 'decided_by_user_id', 'decided_at', 'decision_reason', 'entry_date'];
        $row = fn (string $side): string => '('.implode(', ', array_map(fn (string $column): string => "{$side}.{$column}", $decision)).')';

        Triggers::install('bills', self::VOID_KEEPS_DECISION, 'before update', 'begin
                '.Triggers::checks([[
            "new.status = '{$void}' and old.status is distinct from '{$void}' and {$row('new')} is distinct from {$row('old')}",
            self::VOID_KEEPS_DECISION.': a bill goes to void with its decision as it was',
        ]]).'
                return new;
            end');
    }

    /** The guard of a payment's allocation, and the name its refusal carries. */
    public const string WITHIN_BILL = 'bill_payment_allocations_within_bill';

    /**
     * After a payment's allocation is written (plan E3; design 5.2, Review Focus 1: a bill is never paid beyond what is
     * owed): its bill is locked FOR UPDATE (bills keeps UPDATE; the allocations, insert-only, are never locked), then it
     * is refused unless the bill is approved, of the payment's supplier, and the allocations of payments that stand (not
     * voided) on it add up to no more than its total. "Allocations of unvoided payments" is the same rule as
     * Queries\BillReads::paidOn() in PHP (what a bill owes is its total less them): the two are changed together.
     * PayBills checks first, under the same lock order, for a clean message; this is the backstop. A bill or payment
     * it cannot see (another school's) is left to the foreign keys and RLS.
     *
     * With $confirmedOnly (migration 2027_01_03_000001, Phase E re-review m3), an opening bill that waits to be
     * confirmed (`confirmation_required` and no `confirmed_at`) is not paid either, as PayBills refuses
     * (`bills|payables.payment.opening_unconfirmed`). Without it, the trigger as first installed (before the
     * confirmation columns existed), for that migration's down().
     */
    public static function withinBill(bool $confirmedOnly = false): void
    {
        $approved = BillStatus::Approved->value;
        $unconfirmed = $confirmedOnly
            ? [['bill.confirmation_required and bill.confirmed_at is null', self::WITHIN_BILL.': an opening bill is paid only once it is confirmed']]
            : [];
        $columns = $confirmedOnly ? ', b.confirmation_required, b.confirmed_at' : '';

        Triggers::install('bill_payment_allocations', self::WITHIN_BILL, 'after insert', 'declare
                bill record;
                payment record;
                paid bigint;
            begin
                select b.status, b.supplier_id, b.total_amount'.$columns.' into bill from bills b where b.id = new.bill_id and b.school_id = new.school_id for update;
                if not found then
                    return null;
                end if;
                select p.supplier_id into payment from bill_payments p where p.id = new.bill_payment_id and p.school_id = new.school_id;
                if not found then
                    return null;
                end if;
                select coalesce(sum(a.amount), 0) into paid from bill_payment_allocations a
                    join bill_payments p on p.id = a.bill_payment_id and p.school_id = a.school_id
                    where a.bill_id = new.bill_id and a.school_id = new.school_id and p.voided_at is null;
                '.Triggers::checks([
            ["bill.status is distinct from '{$approved}'", self::WITHIN_BILL.': only an approved bill is paid'],
            ['bill.supplier_id is distinct from payment.supplier_id', self::WITHIN_BILL.': a payment pays bills of its own supplier'],
            ['paid > bill.total_amount', self::WITHIN_BILL.': a bill is never paid beyond its total'],
            ...$unconfirmed,
        ]).'
                return null;
            end');
    }

    /** The guard of a paid bill, and the name its refusal carries. */
    public const string VOID_UNPAID = 'bills_void_unpaid';

    /**
     * Before a bill changes: it moves to `void` only while no payment that stands (not voided) is allocated to it (plan
     * E3: VoidBill refuses first, `bill|payables.bill.void.paid`, under the supplier's lock). The rule of "a payment
     * that stands" is withinBill()'s and BillReads::paidOn()'s.
     */
    public static function voidUnpaid(): void
    {
        $void = BillStatus::Void->value;

        Triggers::install('bills', self::VOID_UNPAID, 'before update', 'begin
                '.Triggers::checks([[
            "new.status = '{$void}' and old.status is distinct from '{$void}' and exists (select 1 from bill_payment_allocations a
                    join bill_payments p on p.id = a.bill_payment_id and p.school_id = a.school_id
                    where a.bill_id = new.id and a.school_id = new.school_id and p.voided_at is null)",
            self::VOID_UNPAID.': a bill with a payment that stands is not voided',
        ]]).'
                return new;
            end');
    }

    /** The check of one line row ($row: `old` or `new`): its bill, if this school's, is still a draft. */
    private static function openCheck(string $row): string
    {
        $draft = BillStatus::Draft->value;

        return "select b.status into bill_status from bills b where b.id = {$row}.bill_id and b.school_id = {$row}.school_id for share;
                    if found and bill_status is distinct from '{$draft}' then
                        ".BlueprintMacros::raiseFor(self::LINES.': a line changes only while its bill is a draft', 'check_violation').'
                    end if;';
    }
}
