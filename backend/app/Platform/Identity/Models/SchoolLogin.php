<?php

declare(strict_types=1);

namespace App\Platform\Identity\Models;

use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Identity\IdentifierType;
use App\Platform\Identity\SubjectKind;
use App\Platform\Tenancy\BelongsToSchool;
use Database\Factories\SchoolLoginFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * A login bound to one record in one school (ARCHITECTURE 3.12). Written only by IdentityBinder.
 * Draft: hard-deleted and deliberately not audited, since an audit row would show the school who has a login.
 * Never exposed to a school screen, export or API resource.
 *
 * @property string $id
 * @property string $school_id
 * @property string $user_id
 * @property SubjectKind $subject_kind
 * @property string|null $staff_id
 * @property string|null $guardian_id
 * @property string|null $student_id
 * @property IdentifierType $matched_on
 * @property Carbon $bound_at
 */
#[Fillable(['user_id', 'subject_kind', 'staff_id', 'guardian_id', 'student_id', 'matched_on', 'bound_at'])]
#[Classified(DataClass::Draft)]
#[UseFactory(SchoolLoginFactory::class)]
class SchoolLogin extends Model
{
    /** @use HasFactory<SchoolLoginFactory> */
    use BelongsToSchool, HasFactory;

    /** The id of the bound record, whichever of staff_id, guardian_id or student_id the kind uses. */
    public function subjectId(): string
    {
        $id = $this->getAttribute($this->subject_kind->column());

        return is_string($id) ? $id : throw new LogicException('A school login has no subject id.');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'subject_kind' => SubjectKind::class,
            'matched_on' => IdentifierType::class,
            'bound_at' => 'datetime',
        ];
    }
}
