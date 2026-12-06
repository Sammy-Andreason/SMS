<?php

declare(strict_types=1);

namespace App\Platform\Database;

use Illuminate\Database\Eloquent\Model;

/**
 * A document that is voided, never deleted (design 3.6): its three void columns, `voided_at`, `voided_by_user_id` and
 * `void_reason`, set once and together by the void's Action (each table's freeze trigger holds them settable once).
 * The one writer of those columns, so every void (Fees' payments and refunds, Payables' bills, payments and vouchers,
 * Banking's transfers and adjustments) fills them alike. Saving is the caller's, with whatever else the void changes.
 *
 * @phpstan-require-extends Model
 */
trait VoidColumns
{
    /** Fills the void columns: voided now, by $userId, for $reason. */
    public function markVoided(string $userId, string $reason): static
    {
        return $this->forceFill(['voided_at' => now(), 'voided_by_user_id' => $userId, 'void_reason' => $reason]);
    }
}
