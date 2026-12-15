<?php

declare(strict_types=1);

namespace App\Modules\Fees\Models;

use App\Modules\Fees\Database\Factories\FeeReminderFactory;
use App\Modules\Fees\ReminderOutcome;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\Student;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Money\Money;
use App\Platform\Money\MoneyCast;
use App\Platform\Notifications\DeliveryStatus;
use App\Platform\Notifications\Models\NotificationDelivery;
use App\Platform\Tenancy\BelongsToSchool;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One student's overdue reminder on one day (design 9.2, D30; C13): the step, what was overdue and since when, the
 * guardian it went to and how it came out (ReminderOutcome), with its SMS delivery's id (no foreign key: the
 * delivery log is a log table). A reminder by the app (`notified`, Stage 2 part 3) names its guardian and no delivery:
 * its inbox row, pushes and email are the Notifier's records. Insert-only (a Fact), so not Auditable: the run's `fees.reminder.run` audit event
 * and the delivery are its record. Written by SendFeeReminders only, one a student a day. It keeps neither the text
 * nor the phone.
 *
 * @property string $id
 * @property string $school_id
 * @property string $student_id
 * @property string|null $guardian_id
 * @property CarbonImmutable $reminder_date
 * @property int $step
 * @property Money $overdue_amount
 * @property CarbonImmutable $oldest_due_on
 * @property ReminderOutcome $outcome
 * @property string|null $delivery_id
 * @property-read Student $student
 * @property-read Guardian|null $guardian
 * @property-read NotificationDelivery|null $delivery
 */
#[Fillable(['student_id', 'guardian_id', 'reminder_date', 'step', 'overdue_amount', 'oldest_due_on', 'outcome', 'delivery_id'])]
#[Classified(DataClass::Fact)]
#[UseFactory(FeeReminderFactory::class)]
class FeeReminder extends Model
{
    /** @use HasFactory<FeeReminderFactory> */
    use BelongsToSchool, HasFactory;

    protected $table = 'fee_reminders';

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /**
     * Its notification delivery (no database foreign key: the delivery log is a log table), for the gateway's own
     * status of a sent reminder.
     *
     * @return BelongsTo<NotificationDelivery, $this>
     */
    public function delivery(): BelongsTo
    {
        return $this->belongsTo(NotificationDelivery::class, 'delivery_id');
    }

    /** Whether its SMS failed: the send raised (`failed`), or the gateway refused one handed to it. */
    public function failedToSend(): bool
    {
        return $this->outcome === ReminderOutcome::Failed
            || ($this->outcome === ReminderOutcome::Sent && $this->delivery?->status === DeliveryStatus::Failed);
    }

    /** @return BelongsTo<Guardian, $this> */
    public function guardian(): BelongsTo
    {
        return $this->belongsTo(Guardian::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'reminder_date' => 'immutable_date',
            'step' => 'integer',
            'overdue_amount' => MoneyCast::class,
            'oldest_due_on' => 'immutable_date',
            'outcome' => ReminderOutcome::class,
        ];
    }
}
