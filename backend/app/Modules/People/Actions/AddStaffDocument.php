<?php

declare(strict_types=1);

namespace App\Modules\People\Actions;

use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffDocument;
use App\Modules\People\StaffDocumentKind;
use App\Platform\Audit\AuditWriter;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Files\FileStore;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Http\UploadedFile;

/**
 * Adds a document to a staff member's record (P4). people.staff.private, from a signed-in request only (as T67: no
 * console caller, so it fails closed). Keys of $input:
 *  - kind: a StaffDocumentKind value (`people.staff.document.kind_invalid`);
 *  - title: required, at most 100 characters (`people.staff.document.title_required`);
 *  - expires_on: optional, a Y-m-d date (`people.staff.document.expires_on_invalid`); blank means none.
 * The fields are checked before the file is stored. The file goes through FileStore::putUpload() under `people`: its
 * type sniffed from the bytes and on the allow-list, a picture re-encoded; a refusal is FileStore's UploadRefused, a
 * FieldError on `file` (`files.*`). Audited `people.staff_document.added`.
 */
final readonly class AddStaffDocument
{
    public const string AUDIT = 'people.staff_document.added';

    /** The longest title. */
    public const int TITLE_MAX = 100;

    public function __construct(private CurrentSchool $current, private FileStore $files, private AuditWriter $audit) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public function handle(Staff $staff, UploadedFile $file, array $input): StaffDocument
    {
        $this->current->require();
        $userId = AccessContext::require('people.staff.private')->userId;

        $kind = FieldInput::enum($input['kind'] ?? null, StaffDocumentKind::class, new FieldError('kind', 'people.staff.document.kind_invalid'));
        $title = FieldInput::requiredText($input['title'] ?? null, new FieldError('title', 'people.staff.document.title_required'), self::TITLE_MAX);
        $expiresOn = FieldInput::date($input['expires_on'] ?? null, new FieldError('expires_on', 'people.staff.document.expires_on_invalid'));

        return Transactions::run(function () use ($staff, $file, $kind, $title, $expiresOn, $userId): StaffDocument {
            $stored = $this->files->putUpload($file, 'people');

            $document = StaffDocument::query()->create([
                'staff_id' => $staff->id,
                'kind' => $kind,
                'title' => $title,
                'file_id' => $stored->id,
                'expires_on' => $expiresOn,
                'uploaded_by_user_id' => $userId,
            ]);
            $this->audit->record(self::AUDIT, $document, after: $document->auditFacts());

            return $document;
        });
    }
}
