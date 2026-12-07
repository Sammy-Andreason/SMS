<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Actions;

use App\Modules\Ledger\Contracts\AccountRef;
use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Modules\Ledger\Contracts\MoneyKind;
use App\Modules\Ledger\Contracts\Poster;
use App\Modules\Ledger\Contracts\PostingKind;
use App\Modules\Ledger\Contracts\PostingLine;
use App\Modules\Ledger\Contracts\PostingRequest;
use App\Modules\Ledger\Contracts\Side;
use App\Modules\Ledger\LedgerPermission;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Ledger\Models\OpeningFigure;
use App\Modules\Ledger\Models\OutstandingItem;
use App\Modules\Ledger\Models\OutstandingList;
use App\Modules\Ledger\OutstandingDirection;
use App\Modules\Ledger\Queries\OpeningReads;
use App\Modules\Ledger\Support\OpeningMonth;
use App\Platform\Audit\AuditWriter;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Money\Money;
use App\Platform\Tenancy\CurrentSchool;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Records a bank's outstanding items at switch-over (Phase F review I-3, controller's ruling): the bank's own statement
 * balance at the start of the switch-over day, the closing balance of the day before ($statementBalance, below
 * zero when overdrawn; a statement line dated on the switch-over day is in the books) and the cheques written and not yet presented (out)
 * and deposits not yet credited (in) that the old books' bank figure holds and the statement does not. The list must
 * tie: the statement balance, less the items out, plus the items in, is the bank's typed opening figure, debit less
 * credit, nothing when none is typed (`statement|ledger.outstanding.not_tied`); so the bank's book balance never moves.
 *
 * Posts, through the Poster, dated the switch-over date: each item its own journal (kind normal,
 * `(ledger.outstanding_item, item id, posted)`), the bank on the item's side with its description as the memo, and
 * Opening balance equity on the other, so it is a money line the matcher (by its reference, LedgerSourceReferences)
 * and a match by hand can take when it presents; and, when the items do not net to nothing, one journal of kind opening
 * `(ledger.outstanding_list, list id, posted)` carrying their net back between the bank and Opening balance equity: a
 * line of an opening journal counts as cleared, so the bank's cleared opening is the statement balance. Between them
 * they put nothing on either account: the opening check and 3900 do not move.
 *
 * Refused: a bank that is not one of the school's postable bank accounts (`account|ledger.outstanding.not_a_bank`),
 * once the switch-over month is closed (`form|ledger.opening.month_closed`), while a list stands on the bank
 * (`account|ledger.outstanding.already`: void it first), no items (`items|ledger.outstanding.none`), and an item
 * dated on or after the switch-over date (the old books end the day before), with no description or no amount (`items.N.date|...date_after_switch_over`,
 * `items.N.description|...description_required`, `items.N.amount|...amount_required`). While it stands,
 * SaveOpeningFigures refuses to change the bank's figure. ledger.journal.post, as the opening screen. Audited
 * `ledger.opening.outstanding_recorded` on the list. Locks: the opening lock, the switch-over month FOR SHARE, then the
 * Poster's.
 */
final readonly class RecordOutstandingItems
{
    public const string AUDIT = 'ledger.opening.outstanding_recorded';

    /** The event of every journal a list posts. */
    public const string EVENT = 'posted';

    public function __construct(private CurrentSchool $current, private OpeningMonth $month, private Poster $poster, private AuditWriter $audit) {}

    /**
     * @param  list<array{date: CarbonImmutable, reference: ?string, description: ?string, direction: OutstandingDirection, amount: Money}>  $items
     */
    public function handle(string $accountId, Money $statementBalance, array $items): OutstandingList
    {
        $access = AccessContext::require(LedgerPermission::JOURNAL_POST);
        $school = $this->current->require();

        return Transactions::run(function () use ($access, $school, $accountId, $statementBalance, $items): OutstandingList {
            OpeningReads::lock($school->id);
            $bank = Str::isUuid($accountId) ? LedgerAccount::query()->find($accountId) : null;
            if ($bank === null || $bank->money_kind !== MoneyKind::Bank || ! $bank->takesPostings()) {
                throw new FieldError('account', 'ledger.outstanding.not_a_bank');
            }
            $switchOver = $this->month->lockOpen() ?? throw new FieldError('form', 'ledger.opening.month_closed');
            if (OutstandingList::query()->where('account_id', $bank->id)->whereNull('voided_at')->exists()) {
                throw new FieldError('account', 'ledger.outstanding.already');
            }

            $clean = self::items($items, $switchOver);
            $net = Money::zero();
            foreach ($clean as $item) {
                $net = $item['direction'] === OutstandingDirection::In ? $net->plus($item['amount']) : $net->minusAllowingNegative($item['amount']);
            }
            $figure = OpeningFigure::query()->where('account_id', $bank->id)->first();
            $typed = $figure === null ? Money::zero() : $figure->debit_amount->minusAllowingNegative($figure->credit_amount);
            $worked = $statementBalance->plus($net);
            if (! $worked->equals($typed)) {
                throw new FieldError('statement', 'ledger.outstanding.not_tied', ['figure' => $typed->format(), 'worked' => $worked->format()]);
            }

            $list = OutstandingList::query()->create([
                'account_id' => $bank->id,
                'statement_amount' => $statementBalance->abs(),
                'statement_side' => $statementBalance->chhetrum < 0 ? Side::Credit : Side::Debit,
                'recorded_by_user_id' => $access->userId,
                'recorded_at' => now(),
            ]);
            foreach ($clean as $index => $item) {
                $row = OutstandingItem::query()->create([
                    'outstanding_list_id' => $list->id,
                    'line_no' => $index + 1,
                    'item_date' => $item['date']->toDateString(),
                    'reference' => $item['reference'],
                    'description' => $item['description'],
                    'direction' => $item['direction'],
                    'amount' => $item['amount'],
                ]);
                $side = $item['direction']->side();
                $this->poster->post(new PostingRequest($switchOver, (string) __('ledger.outstanding.item_journal', ['date' => $item['date']->format('j M Y')]), OutstandingItem::SOURCE_TYPE, $row->id, self::EVENT, [
                    new PostingLine(AccountRef::id($bank->id), $side, $item['amount'], memo: $item['description']),
                    new PostingLine(AccountRef::mapping(ChartAccounts::OPENING_EQUITY), $side === Side::Debit ? Side::Credit : Side::Debit, $item['amount']),
                ]));
            }
            // The items' net back, kind opening, so it counts as cleared: the bank's cleared opening is the statement's.
            if (! $net->isZero()) {
                $back = $net->isPositive() ? Side::Credit : Side::Debit;
                $this->poster->post(new PostingRequest($switchOver, (string) __('ledger.outstanding.list_journal'), OutstandingList::SOURCE_TYPE, $list->id, self::EVENT, [
                    new PostingLine(AccountRef::id($bank->id), $back, $net->abs()),
                    new PostingLine(AccountRef::mapping(ChartAccounts::OPENING_EQUITY), $back === Side::Debit ? Side::Credit : Side::Debit, $net->abs()),
                ], PostingKind::Opening));
            }
            $this->audit->record(self::AUDIT, $list, after: [...$list->auditFacts(), 'items' => count($clean)]);

            return $list;
        });
    }

    /**
     * The items checked, their text trimmed.
     *
     * @param  list<array{date: CarbonImmutable, reference: ?string, description: ?string, direction: OutstandingDirection, amount: Money}>  $items
     * @return list<array{date: CarbonImmutable, reference: ?string, description: string, direction: OutstandingDirection, amount: Money}>
     */
    private static function items(array $items, CarbonImmutable $switchOver): array
    {
        if ($items === []) {
            throw new FieldError('items', 'ledger.outstanding.none');
        }
        $clean = [];
        foreach ($items as $index => $item) {
            if ($item['date']->toDateString() >= $switchOver->toDateString()) {
                throw new FieldError("items.{$index}.date", 'ledger.outstanding.date_after_switch_over', ['date' => $switchOver->format('j M Y')]);
            }
            $description = FieldInput::requiredText($item['description'], new FieldError("items.{$index}.description", 'ledger.outstanding.description_required'));
            if (! $item['amount']->isPositive()) {
                throw new FieldError("items.{$index}.amount", 'ledger.outstanding.amount_required');
            }
            $reference = FieldInput::text($item['reference'], new FieldError("items.{$index}.reference", 'ledger.outstanding.reference_too_long'));
            $clean[] = [...$item, 'description' => $description, 'reference' => $reference];
        }

        return $clean;
    }
}
