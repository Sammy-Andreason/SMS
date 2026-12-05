<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Actions;

use App\Modules\Ledger\Contracts\AccountRef;
use App\Modules\Ledger\Contracts\JournalRef;
use App\Modules\Ledger\Contracts\Poster;
use App\Modules\Ledger\Contracts\PostingKind;
use App\Modules\Ledger\Contracts\PostingLine;
use App\Modules\Ledger\Contracts\PostingRequest;
use App\Modules\Ledger\Contracts\Side;
use App\Modules\Ledger\LedgerPermission;
use App\Modules\Ledger\Models\OpeningEntry;
use App\Modules\Ledger\Models\OpeningFigure;
use App\Modules\Ledger\Queries\OpeningReads;
use App\Modules\Ledger\Support\OpeningMonth;
use App\Platform\Audit\AuditWriter;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Money\Money;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Posts the opening journal (design 3.16, 4.4 P19; D46; plan L4, M11) from the figures typed: dated the switch-over
 * date, kind opening, `('ledger.opening', entry id, 'posted')`, through the Poster (PostingKind::Opening; only an
 * opening journal may carry 3100 Accumulated surplus). One line per figure on an account that is not a control
 * account (receivable, advance and payable come in through their own modules' opening documents and are compared by
 * the check), in account code order, and one line on Opening balance equity (`ledger.opening_equity`) for what they
 * differ by, when they do. A figure typed on 3900 itself posts as typed. Refused: while an opening journal is in
 * force (`form|ledger.opening.already_posted`: reverse it first), once the switch-over month is closed
 * (`form|ledger.opening.month_closed`), with no figure on an account that is not a control account
 * (`form|ledger.opening.no_figures`), and a figure on an account no longer postable
 * (`form|ledger.opening.account_not_postable`). Writes an opening entry (who, when) and audits
 * `ledger.journal.posted` on it. ledger.journal.post. Locks: the opening lock, the switch-over month FOR SHARE, then
 * the Poster's.
 */
final readonly class PostOpeningJournal
{
    /** The source type of the opening journal (P19), and its one event. */
    public const string SOURCE_TYPE = OpeningEntry::SOURCE_TYPE;

    public const string EVENT = OpeningEntry::EVENT;

    public function __construct(private CurrentSchool $current, private OpeningMonth $month, private Poster $poster, private AuditWriter $audit) {}

    public function handle(): JournalRef
    {
        $access = AccessContext::require(LedgerPermission::JOURNAL_POST);
        $school = $this->current->require();

        return Transactions::run(function () use ($access, $school): JournalRef {
            OpeningReads::lock($school->id);
            $switchOver = $this->month->lockOpen() ?? throw new FieldError('form', 'ledger.opening.month_closed');
            if (OpeningReads::inForce() !== null) {
                throw new FieldError('form', 'ledger.opening.already_posted');
            }

            $figures = OpeningFigure::query()->join('ledger_accounts as a', 'a.id', '=', 'ledger_opening_figures.account_id')
                ->where('a.is_control', false)->orderBy('a.code')
                ->get(['ledger_opening_figures.*', 'a.is_postable', 'a.archived_at']);
            if ($figures->isEmpty()) {
                throw new FieldError('form', 'ledger.opening.no_figures');
            }

            $lines = [];
            $net = Money::zero();
            foreach ($figures as $figure) {
                if ($figure->getAttribute('is_postable') !== true || $figure->getAttribute('archived_at') !== null) {
                    throw new FieldError('form', 'ledger.opening.account_not_postable');
                }
                $debit = $figure->debit_amount->isPositive();
                $lines[] = new PostingLine(AccountRef::id($figure->account_id), $debit ? Side::Debit : Side::Credit, $debit ? $figure->debit_amount : $figure->credit_amount);
                $net = $net->plus($figure->debit_amount)->minusAllowingNegative($figure->credit_amount);
            }
            // What the figures differ by, on the side that balances the journal.
            if ($net->isPositive()) {
                $lines[] = new PostingLine(AccountRef::mapping(OpeningReads::OPENING_EQUITY), Side::Credit, $net);
            } elseif (! $net->isZero()) {
                $lines[] = new PostingLine(AccountRef::mapping(OpeningReads::OPENING_EQUITY), Side::Debit, Money::zero()->minusAllowingNegative($net));
            }

            $entry = OpeningEntry::query()->create(['posted_by_user_id' => $access->userId, 'posted_at' => now()]);
            $ref = $this->poster->post(new PostingRequest($switchOver, (string) __('ledger.opening.journal_description'), self::SOURCE_TYPE, $entry->id, self::EVENT, $lines, PostingKind::Opening));
            $this->audit->record('ledger.journal.posted', $entry, after: ['journal_id' => $ref->id, 'journal_no' => $ref->journalNo]);

            return $ref;
        });
    }
}
