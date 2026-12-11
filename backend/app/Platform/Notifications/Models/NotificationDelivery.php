<?php

declare(strict_types=1);

namespace App\Platform\Notifications\Models;

use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Money\Money;
use App\Platform\Money\MoneyCast;
use App\Platform\Notifications\Channel;
use App\Platform\Notifications\DeliveryStatus;
use App\Platform\Tenancy\BelongsToSchool;
use Database\Factories\NotificationDeliveryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One message the Notifier sent or skipped (table `notification_deliveries`): a log row, which nothing points at by
 * foreign key. Written by the Notifier, moved to sent or failed by SendSmsDelivery or SendEmailDelivery, and
 * otherwise frozen. It holds whom it went to but not the text.
 *
 * @property string $id
 * @property string $school_id
 * @property string $type a registered notification type, `module.name`
 * @property Channel $channel
 * @property string $recipient_kind
 * @property string|null $recipient_id
 * @property string $to_value the phone or email it went to
 * @property DeliveryStatus $status
 * @property int $segments
 * @property string|null $provider_ref
 * @property Money $cost_amount
 * @property string|null $error the class of the error a failed send raised
 * @property Carbon|null $sent_at
 * @property Carbon $created_at
 */
#[Fillable(['type', 'channel', 'recipient_kind', 'recipient_id', 'to_value', 'status', 'segments', 'cost_amount', 'created_at', 'updated_at'])]
#[Classified(DataClass::Fact)]
#[UseFactory(NotificationDeliveryFactory::class)]
class NotificationDelivery extends Model
{
    /** @use HasFactory<NotificationDeliveryFactory> */
    use BelongsToSchool, HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'channel' => Channel::class,
            'status' => DeliveryStatus::class,
            'segments' => 'integer',
            'cost_amount' => MoneyCast::class,
            'sent_at' => 'datetime',
        ];
    }
}
