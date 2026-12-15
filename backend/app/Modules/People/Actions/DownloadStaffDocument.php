<?php

declare(strict_types=1);

namespace App\Modules\People\Actions;

use App\Modules\People\Models\StaffDocument;
use App\Platform\Audit\AuditWriter;
use App\Platform\Authorization\AccessContext;
use App\Platform\Files\Models\StoredFile;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Hands out a staff member's document to download (ruling T92): a copy of an identity document leaves the system, so
 * each download is audited `people.staff_document.downloaded` on the document, by whom and when (AuditWriter), with
 * nothing of its content. people.staff.private, from a signed-in request only (as T67). A voided document is refused
 * (`document|people.staff.document.already_voided`), so a page drawn before the void says so in words (phase review
 * M3). The caller mints the file's short-lived link.
 */
final readonly class DownloadStaffDocument
{
    public const string AUDIT = 'people.staff_document.downloaded';

    public function __construct(private CurrentSchool $current, private AuditWriter $audit) {}

    public function handle(StaffDocument $doc): StoredFile
    {
        $this->current->require();
        AccessContext::require('people.staff.private');

        if ($doc->voided_at !== null) {
            throw new FieldError('document', 'people.staff.document.already_voided');
        }

        $this->audit->record(self::AUDIT, $doc);

        return $doc->file;
    }
}
