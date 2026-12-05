<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Actions;

use App\Modules\Ledger\Actions\Concerns\HandlesJournalDrafts;
use App\Modules\Ledger\Contracts\PartyRef;
use App\Modules\Ledger\Contracts\Side;
use App\Modules\Ledger\JournalDraftStatus;
use App\Modules\Ledger\LedgerPermission;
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
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;

/**
 * Saves a manual journal draft (design 3.11; plan L3, M8): new ($draft null, its author the signed-in user) or one
 * still a draft (`form|ledger.manual.not_a_draft` otherwise), its lines rewritten whole. Work in progress: an
 * unbalanced draft is saved too, but it keeps at least one line (`lines|ledger.manual.no_lines`), each on one of the
 * school's accounts (`lines|ledger.manual.account_invalid`) with a positive amount
 * (`lines|ledger.manual.amount_positive`) and any party one the school knows (`lines|ledger.manual.party_unknown`; a
 * supplier's `lines|ledger.manual.party_supplier_unknown`);
 * whether it can post is PostManualJournal's to say. The override reason is kept trimmed, or none. Every save records
 * the signed-in user as its last editor and among its editors (re-review I1b).
 * ledger.journal.post. Locks: the draft FOR UPDATE (an edit).
 */
final readonly class SaveJournalDraft
{
    use HandlesJournalDrafts;

    public function __construct(private CurrentSchool $current) {}

    /**
     * @param  list<array{account_id: string, side: Side, amount: Money, party: ?PartyRef, memo: ?string}>  $lines
     */
    public function handle(?JournalDraft $draft, CarbonImmutable $entryDate, string $description, array $lines, ?string $overrideReason): JournalDraft
    {
        $userId = AccessContext::require(LedgerPermission::JOURNAL_POST)->userId;
        $this->current->require();

        $description = FieldInput::requiredText($description, new FieldError('description', 'ledger.manual.description_required'));
        $rows = self::rows($lines);
        self::assertKnownParties(array_column($lines, 'party'));
        $override = FieldInput::text($overrideReason, new FieldError('override_reason', 'ledger.manual.override_reason_long'), FieldInput::MAX_LONG_TEXT);

        return Transactions::run(function () use ($draft, $entryDate, $description, $rows, $override, $userId): JournalDraft {
            if ($draft === null) {
                $locked = new JournalDraft(['status' => JournalDraftStatus::Draft]);
                $locked->forceFill(['created_by_user_id' => $userId]);
            } else {
                $locked = self::lockDraft($draft);
                if (! $locked->status->isEditable()) {
                    throw new FieldError('form', 'ledger.manual.not_a_draft');
                }
            }

            // Every editor counts as its maker for the approval, as its author does (re-review I1b): kept, each once,
            // with whoever was its last editor before its editors were kept (fix round 4).
            $locked->forceFill([
                'updated_by_user_id' => $userId,
                'editor_user_ids' => array_values(array_unique([...$locked->makers(), $userId])),
            ])->fill([
                'entry_date' => $entryDate->toDateString(),
                'description' => $description,
                'override_reason' => $override,
                'total_amount' => Money::sum(array_column($rows, 'debit_amount'))->max(Money::sum(array_column($rows, 'credit_amount'))),
            ])->save();

            return self::writeLines($locked, $rows);
        });
    }

    /**
     * $draft's lines replaced by $rows (plan M8: the lines are its work in progress; the draft itself is never
     * deleted), and set as its loaded lines.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    public static function writeLines(JournalDraft $draft, array $rows): JournalDraft
    {
        foreach ($draft->lines()->get() as $old) {
            $old->delete();
        }
        $written = [];
        foreach ($rows as $index => $row) {
            $written[] = JournalDraftLine::query()->create([...$row, 'journal_draft_id' => $draft->id, 'line_no' => $index + 1]);
        }

        return $draft->setRelation('lines', new Collection($written));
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
