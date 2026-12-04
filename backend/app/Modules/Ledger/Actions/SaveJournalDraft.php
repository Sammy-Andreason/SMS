<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Actions;

use App\Modules\Ledger\Actions\Concerns\HandlesJournalDrafts;
use App\Modules\Ledger\Contracts\PartyRef;
use App\Modules\Ledger\Contracts\Side;
use App\Modules\Ledger\JournalDraftStatus;
use App\Modules\Ledger\Models\JournalDraft;
use App\Modules\Ledger\Models\JournalDraftLine;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Money\Money;
use App\Platform\Tenancy\CurrentSchool;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Saves a manual journal draft (design 3.11; plan L3, M8): new ($draft null) or one still a draft, whose lines are
 * rewritten whole. Work in progress: an unbalanced draft is saved too, but it keeps at least one line
 * (`lines|ledger.manual.no_lines`), each on one of the school's accounts (`lines|ledger.manual.account_invalid`) with
 * a positive amount (`lines|ledger.manual.amount_positive`); whether it can post is PostManualJournal's to say. A draft
 * that is no longer a draft (submitted, decided, posted) is refused (`form|ledger.manual.not_a_draft`). The override
 * reason is kept trimmed, or none.
 *
 * With $copyOf (a rejected draft, which is final: plan M8), a new draft with its lines and override reason, under
 * $entryDate and $description; $lines is not read. Only a rejected draft is copied
 * (`form|ledger.manual.copy_rejected_only`). ledger.journal.post. Locks: the draft FOR UPDATE (an edit).
 */
final readonly class SaveJournalDraft
{
    use HandlesJournalDrafts;

    public function __construct(private CurrentSchool $current) {}

    /**
     * @param  list<array{account_id: string, side: Side, amount: Money, party: ?PartyRef, memo: ?string}>  $lines
     */
    public function handle(?JournalDraft $draft, CarbonImmutable $entryDate, string $description, array $lines, ?string $overrideReason, ?JournalDraft $copyOf = null): JournalDraft
    {
        AccessContext::require(self::POST_PERMISSION);
        $this->current->require();

        $description = FieldInput::requiredText($description, new FieldError('description', 'ledger.manual.description_required'));

        if ($copyOf !== null) {
            if ($copyOf->status !== JournalDraftStatus::Rejected) {
                throw new FieldError('form', 'ledger.manual.copy_rejected_only');
            }
            $overrideReason = $copyOf->override_reason;
            $lines = array_map(fn (JournalDraftLine $line): array => [
                'account_id' => $line->account_id,
                'side' => $line->debit_amount->isPositive() ? Side::Debit : Side::Credit,
                'amount' => $line->amount(),
                'party' => $line->party(),
                'memo' => $line->memo,
            ], array_values($copyOf->lines()->get()->all()));
            $draft = null;
        }

        $rows = self::rows($lines);
        $override = FieldInput::text($overrideReason, new FieldError('override_reason', 'ledger.manual.override_reason_long'), FieldInput::MAX_LONG_TEXT);

        return Transactions::run(function () use ($draft, $entryDate, $description, $rows, $override): JournalDraft {
            if ($draft === null) {
                $locked = new JournalDraft(['status' => JournalDraftStatus::Draft]);
            } else {
                $locked = self::lockDraft($draft);
                if ($locked->status !== JournalDraftStatus::Draft) {
                    throw new FieldError('form', 'ledger.manual.not_a_draft');
                }
            }

            $locked->fill([
                'entry_date' => $entryDate->toDateString(),
                'description' => $description,
                'override_reason' => $override,
                'total_amount' => Money::sum(array_column($rows, 'debit_amount'))->max(Money::sum(array_column($rows, 'credit_amount'))),
            ])->save();

            // The lines are the draft's work in progress, rewritten whole (plan M8: the draft itself is never deleted).
            foreach ($locked->lines()->get() as $old) {
                $old->delete();
            }
            foreach ($rows as $index => $row) {
                JournalDraftLine::query()->create([...$row, 'journal_draft_id' => $locked->id, 'line_no' => $index + 1]);
            }

            return $locked->setRelation('lines', $locked->lines()->get());
        });
    }

    /**
     * The lines as rows to write, checked.
     *
     * @param  list<array{account_id: string, side: Side, amount: Money, party: ?PartyRef, memo: ?string}>  $lines
     * @return list<array{account_id: string, debit_amount: Money, credit_amount: Money, party_kind: mixed, party_id: ?string, memo: ?string}>
     */
    private static function rows(array $lines): array
    {
        if ($lines === []) {
            throw new FieldError('lines', 'ledger.manual.no_lines');
        }

        $known = LedgerAccount::query()->whereKey(array_values(array_filter(array_column($lines, 'account_id'), Str::isUuid(...))))->pluck('id')->all();
        $rows = [];
        foreach ($lines as $line) {
            if (! in_array($line['account_id'], $known, true)) {
                throw new FieldError('lines', 'ledger.manual.account_invalid');
            }
            if (! $line['amount']->isPositive()) {
                throw new FieldError('lines', 'ledger.manual.amount_positive');
            }
            $rows[] = [
                'account_id' => $line['account_id'],
                'debit_amount' => $line['side'] === Side::Debit ? $line['amount'] : Money::zero(),
                'credit_amount' => $line['side'] === Side::Credit ? $line['amount'] : Money::zero(),
                'party_kind' => $line['party']?->kind,
                'party_id' => $line['party']?->id,
                'memo' => FieldInput::text($line['memo'], new FieldError('lines', 'ledger.manual.memo_long')),
            ];
        }

        return $rows;
    }
}
