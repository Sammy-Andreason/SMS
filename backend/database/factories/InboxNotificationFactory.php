<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Platform\Identity\SubjectKind;
use App\Platform\Notifications\Models\InboxNotification;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Tests only: real inbox rows are written by Notifier::notify(). An unread notice to a guardian, of the current school.
 *
 * @extends Factory<InboxNotification>
 */
class InboxNotificationFactory extends Factory
{
    protected $model = InboxNotification::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'type' => 'attendance.absent',
            'recipient_kind' => SubjectKind::Guardian,
            'recipient_id' => (string) Str::uuid7(),
            'title' => 'Absence at roll call',
            'body' => 'Marked absent at roll call today.',
            'target_kind' => 'attendance.day',
            'target_id' => (string) Str::uuid7(),
        ];
    }
}
