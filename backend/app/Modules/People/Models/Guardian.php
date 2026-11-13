<?php

declare(strict_types=1);

namespace App\Modules\People\Models;

use App\Modules\People\Database\Factories\GuardianFactory;
use App\Platform\Audit\Auditable;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Identity\ReconcilesLogins;
use App\Platform\Identity\SubjectKind;
use App\Platform\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A parent or guardian known to one school (minimal: the columns identity needs; Task 11 extends it).
 *
 * @property string $id
 * @property string $school_id
 * @property string $name
 * @property string|null $email normalised: lowercase, trimmed
 * @property string|null $phone normalised: E.164
 */
#[Fillable(['name', 'email', 'phone'])]
#[Classified(DataClass::Master)]
#[UseFactory(GuardianFactory::class)]
class Guardian extends Model
{
    /** @use HasFactory<GuardianFactory> */
    use Auditable, BelongsToSchool, HasFactory, ReconcilesLogins;

    protected $table = 'guardians';

    public function loginSubjectKind(): SubjectKind
    {
        return SubjectKind::Guardian;
    }
}
