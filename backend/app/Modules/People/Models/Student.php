<?php

declare(strict_types=1);

namespace App\Modules\People\Models;

use App\Modules\People\Database\Factories\StudentFactory;
use App\Modules\People\StudentStatus;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A student of one school (minimal: the columns identity needs; Task 11 extends it).
 *
 * @property string $id
 * @property string $school_id
 * @property string $first_name
 * @property string $last_name
 * @property string|null $email normalised: lowercase, trimmed
 * @property string|null $phone normalised: E.164
 * @property bool $login_enabled the school lets this student sign in (PRD 6.2)
 * @property StudentStatus $status
 */
#[Fillable(['first_name', 'last_name', 'email', 'phone', 'login_enabled', 'status'])]
#[Classified(DataClass::Master)]
#[UseFactory(StudentFactory::class)]
class Student extends Model
{
    /** @use HasFactory<StudentFactory> */
    use BelongsToSchool, HasFactory;

    protected $table = 'students';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'login_enabled' => 'boolean',
            'status' => StudentStatus::class,
        ];
    }
}
