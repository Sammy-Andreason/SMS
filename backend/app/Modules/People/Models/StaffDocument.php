<?php

declare(strict_types=1);

namespace App\Modules\People\Models;

use App\Modules\People\Database\Factories\StaffDocumentFactory;
use App\Modules\People\StaffDocumentKind;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Database\VoidColumns;
use App\Platform\Files\Models\StoredFile;
use App\Platform\Tenancy\BelongsToSchool;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A staff member's document (P4): its kind, a title, the stored file and an optional expiry. A voidable Fact: frozen
 * once written, the void columns set once together; a voided document is hidden from the staff page and kept, its file
 * too (T12). people.staff.private's alone. Made by AddStaffDocument, voided by VoidStaffDocument; audited by both.
 *
 * @property string $id
 * @property string $school_id
 * @property string $staff_id
 * @property StaffDocumentKind $kind
 * @property string $title
 * @property string $file_id
 * @property CarbonImmutable|null $expires_on
 * @property string $uploaded_by_user_id
 * @property CarbonImmutable|null $voided_at
 * @property string|null $voided_by_user_id
 * @property string|null $void_reason
 * @property CarbonImmutable $created_at
 * @property-read Staff $staff
 * @property-read StoredFile $file
 */
#[Fillable(['staff_id', 'kind', 'title', 'file_id', 'expires_on', 'uploaded_by_user_id'])]
#[Classified(DataClass::Fact)]
#[UseFactory(StaffDocumentFactory::class)]
class StaffDocument extends Model
{
    /** @use HasFactory<StaffDocumentFactory> */
    use BelongsToSchool, HasFactory, VoidColumns;

    protected $table = 'staff_documents';

    /**
     * What an audit event of it says.
     *
     * @return array{staff_id: string, kind: string, title: string, file_id: string}
     */
    public function auditFacts(): array
    {
        return ['staff_id' => $this->staff_id, 'kind' => $this->kind->value, 'title' => $this->title, 'file_id' => $this->file_id];
    }

    /** @return BelongsTo<Staff, $this> */
    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }

    /** @return BelongsTo<StoredFile, $this> */
    public function file(): BelongsTo
    {
        return $this->belongsTo(StoredFile::class, 'file_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => StaffDocumentKind::class,
            'expires_on' => 'immutable_date',
            'voided_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }
}
