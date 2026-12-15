<?php

declare(strict_types=1);

namespace App\Modules\People\Models;

use App\Modules\People\Database\Factories\StaffEndReminderFactory;
use App\Modules\People\StaffEndKind;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A contract or probation end the principals were reminded of (P5, T13): one per staff member, kind and end date.
 * Insert-only (a Fact), so not Auditable: the inbox notices are its record. Written by RemindStaffEndDates only.
 *
 * @property string $id
 * @property string $school_id
 * @property string $staff_id
 * @property StaffEndKind $kind
 * @property CarbonImmutable $ends_on
 * @property CarbonImmutable $sent_at
 * @property-read Staff $staff
 */
#[Fillable(['staff_id', 'kind', 'ends_on', 'sent_at'])]
#[Classified(DataClass::Fact)]
#[UseFactory(StaffEndReminderFactory::class)]
class StaffEndReminder extends Model
{
    /** @use HasFactory<StaffEndReminderFactory> */
    use BelongsToSchool, HasFactory;

    protected $table = 'staff_end_reminders';

    /** @return BelongsTo<Staff, $this> */
    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => StaffEndKind::class,
            'ends_on' => 'immutable_date',
            'sent_at' => 'immutable_datetime',
        ];
    }
}
