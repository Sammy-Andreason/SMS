<?php

declare(strict_types=1);

namespace App\Platform\Notifications;

/**
 * Where one delivery stands. A delivery is written `queued` (and metered) in the send transaction, or `skipped_cap`
 * when the school's SMS cap would be passed (never metered); SendSmsDelivery or SendEmailDelivery then moves a queued
 * one to `sent` or `failed`. An email is never metered or capped.
 */
enum DeliveryStatus: string
{
    case Queued = 'queued';
    case Sent = 'sent';
    case Failed = 'failed';
    case SkippedCap = 'skipped_cap';
}
