<?php

declare(strict_types=1);

namespace App\Modules\Overview\Models;

use App\Modules\Overview\Database\Factories\RollCallReminderFactory;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A section's roll-call taker reminded by the principal on a day (table `roll_call_reminders`, G1, P29; insert-only,
 * written by RemindRollCall): once per section, day and taker (owner decision D51: a stand-in is reminded too).
 *
 * @property string $id
 * @property string $school_id
 * @property Carbon $reminder_date
 * @property string $section_id
 * @property string $taker_staff_id
 * @property string $reminded_by_user_id
 * @property Carbon $reminded_at
 */
#[Fillable(['reminder_date', 'section_id', 'taker_staff_id', 'reminded_by_user_id', 'reminded_at'])]
#[Classified(DataClass::Fact)]
#[UseFactory(RollCallReminderFactory::class)]
class RollCallReminder extends Model
{
    /** @use HasFactory<RollCallReminderFactory> */
    use BelongsToSchool, HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['reminder_date' => 'date', 'reminded_at' => 'datetime'];
    }
}
