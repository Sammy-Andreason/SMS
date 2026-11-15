<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Platform\Money\Money;
use App\Platform\Notifications\Channel;
use App\Platform\Notifications\DeliveryStatus;
use App\Platform\Notifications\Models\NotificationDelivery;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Tests only: real deliveries are written by the Notifier. A sent one-segment SMS to a guardian, of the current school.
 *
 * @extends Factory<NotificationDelivery>
 */
class NotificationDeliveryFactory extends Factory
{
    protected $model = NotificationDelivery::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'type' => 'notice.reminder',
            'channel' => Channel::Sms,
            'recipient_kind' => 'guardian',
            'recipient_id' => (string) Str::uuid7(),
            'to_value' => '+97517'.fake()->numerify('######'),
            'status' => DeliveryStatus::Sent,
            'segments' => 1,
            'cost_amount' => Money::zero(),
        ];
    }
}
