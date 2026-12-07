<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Actions;

use App\Modules\Ledger\Contracts\Poster;
use App\Modules\Ledger\LedgerPermission;
use App\Modules\Ledger\Models\Journal;
use App\Modules\Ledger\Models\OutstandingItem;
use App\Modules\Ledger\Models\OutstandingList;
use App\Modules\Ledger\Queries\OpeningReads;
use App\Modules\Ledger\Support\OpeningMonth;
use App\Platform\Audit\AuditWriter;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Voids a bank's list of outstanding items (Phase F review I-3): reverses, through the Poster, every journal it posted
 * (each item's and the net back), each under `voided`, dated the switch-over date (its month is open), and marks the
 * list voided; the bank's figure may then change and a list be recorded again. A match a statement line holds on an
 * item's line goes stale (Banking reads a reversed line so), and a reconciliation that counted it falls into doubt.
 * ledger.journal.post, with a reason (`reason|ledger.outstanding.void.reason_required`). Refused once the switch-over
 * month is closed (`form|ledger.opening.month_closed`), as reversing the opening journal is, and twice
 * (`list|ledger.outstanding.void.already_voided`). Audited `ledger.opening.outstanding_voided` with the reason.
 * Locks, in the written order: the opening advisory lock (which every writer of a list takes first), the list FOR
 * UPDATE (its own row, step 4), the switch-over month FOR SHARE (step 6), then the Poster's.
 */
final readonly class VoidOutstandingItems
{
    public const string AUDIT = 'ledger.opening.outstanding_voided';

    /** The event of each reversal. */
    public const string EVENT = 'voided';

    public function __construct(private CurrentSchool $current, private OpeningMonth $month, private Poster $poster, private AuditWriter $audit) {}

    public function handle(OutstandingList $list, ?string $reason): OutstandingList
    {
        $userId = AccessContext::require(LedgerPermission::JOURNAL_POST)->userId;
        $school = $this->current->require();
        $reason = FieldInput::requiredText($reason, new FieldError('reason', 'ledger.outstanding.void.reason_required'), FieldInput::MAX_LONG_TEXT);

        return Transactions::run(function () use ($school, $list, $userId, $reason): OutstandingList {
            OpeningReads::lock($school->id);
            // The document's own row (step 4) before the entry month (step 6), as the written order puts them.
            $locked = OutstandingList::query()->lockForUpdate()->findOrFail($list->id);
            if ($this->month->lockOpen() === null) {
                throw new FieldError('form', 'ledger.opening.month_closed');
            }
            if ($locked->voided_at !== null) {
                throw new FieldError('list', 'ledger.outstanding.void.already_voided');
            }

            $sources = [[OutstandingList::SOURCE_TYPE, $locked->id]];
            foreach ($locked->items()->get(['id']) as $item) {
                $sources[] = [OutstandingItem::SOURCE_TYPE, $item->id];
            }
            foreach ($sources as [$type, $id]) {
                // The net back is posted only when the items do not net to nothing.
                if (Journal::query()->where('source_type', $type)->where('source_id', $id)->where('source_event', RecordOutstandingItems::EVENT)->exists()) {
                    $this->poster->reverseSource($type, $id, RecordOutstandingItems::EVENT, $reason, self::EVENT);
                }
            }

            $locked->markVoided($userId, $reason)->save();
            $this->audit->record(self::AUDIT, $locked, after: $locked->auditFacts(), reason: $reason);
            $list->setRawAttributes($locked->getAttributes(), true);

            return $locked;
        });
    }
}
