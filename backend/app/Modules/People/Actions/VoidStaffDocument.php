<?php

declare(strict_types=1);

namespace App\Modules\People\Actions;

use App\Modules\People\Models\StaffDocument;
use App\Platform\Audit\AuditWriter;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Voids a staff member's document (P4, T12): it leaves the staff page, and its row and its file are kept. There is no
 * delete. people.staff.private, from a signed-in request only, with a reason of at most 200 characters
 * (`reason|people.staff.document.reason_required`). Under the document's row FOR UPDATE: voided once
 * (`document|people.staff.document.already_voided`). Audited `people.staff_document.voided` with the reason.
 */
final readonly class VoidStaffDocument
{
    public const string AUDIT = 'people.staff_document.voided';

    /** The longest reason. */
    public const int REASON_MAX = 200;

    public function __construct(private CurrentSchool $current, private AuditWriter $audit) {}

    public function handle(StaffDocument $doc, string $reason): void
    {
        $this->current->require();
        $userId = AccessContext::require('people.staff.private')->userId;
        $reason = FieldInput::requiredText($reason, new FieldError('reason', 'people.staff.document.reason_required'), self::REASON_MAX);

        Transactions::run(function () use ($doc, $userId, $reason): void {
            $locked = StaffDocument::query()->whereKey($doc->id)->lockForUpdate()->first()
                ?? throw new FieldError('document', 'people.staff.document.not_found');
            if ($locked->voided_at !== null) {
                throw new FieldError('document', 'people.staff.document.already_voided');
            }

            $locked->markVoided($userId, $reason)->save();
            $this->audit->record(self::AUDIT, $locked, after: $locked->auditFacts(), reason: $reason);
            // The caller's copy shows what is stored.
            $doc->setRawAttributes($locked->getAttributes(), true);
        });
    }
}
