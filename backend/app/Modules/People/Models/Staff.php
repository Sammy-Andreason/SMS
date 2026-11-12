<?php

declare(strict_types=1);

namespace App\Modules\People\Models;

use App\Modules\People\Database\Factories\StaffFactory;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A staff member of one school (minimal: the columns identity needs; Task 8 extends it).
 *
 * @property string $id
 * @property string $school_id
 * @property string $name
 * @property string|null $email normalised: lowercase, trimmed
 * @property string|null $phone normalised: E.164
 * @property Carbon|null $archived_at
 */
#[Fillable(['name', 'email', 'phone', 'archived_at'])]
#[Classified(DataClass::Master)]
#[UseFactory(StaffFactory::class)]
class Staff extends Model
{
    /** @use HasFactory<StaffFactory> */
    use BelongsToSchool, HasFactory;

    protected $table = 'staff';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['archived_at' => 'datetime'];
    }
}
