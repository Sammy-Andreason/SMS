<?php

declare(strict_types=1);

namespace App\Platform\Database;

use App\Platform\Identity\Models\User;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\VoidedNote;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * A document that is voided, never deleted (design 3.6): its three void columns, `voided_at`, `voided_by_user_id` and
 * `void_reason`, set once and together by the void's Action (each table's freeze trigger holds them settable once).
 * The one writer of those columns, so every void (Fees' payments and refunds, Payables' bills, payments and vouchers,
 * Banking's transfers and adjustments) fills them alike. Saving is the caller's, with whatever else the void changes.
 * And the one way a voided document says so (voidedNote(), in its module's words: voidedNoteKey()).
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

    /** "Voided on 16 Nov 2026 by Karma Choden: Entered twice", in the school's time zone; null while it stands. */
    public function voidedNote(SchoolClock $clock): ?string
    {
        $voidedAt = $this->getAttribute('voided_at');
        if (! $voidedAt instanceof DateTimeInterface) {
            return null;
        }
        // The voider as a list eager loaded them (`voidedBy`), or read now and kept on the model, so a page that asks
        // again reads it once (F1 re-review m6).
        if (! $this->relationLoaded('voidedBy')) {
            $this->setRelation('voidedBy', User::query()->find($this->getAttribute('voided_by_user_id')));
        }
        $by = $this->getRelation('voidedBy');
        $reason = $this->getAttribute('void_reason');

        return (new VoidedNote($clock))->of($voidedAt, $by instanceof User ? $by->display_name : null, is_string($reason) ? $reason : null, $this->voidedNoteKey());
    }

    /** The message key of voidedNote() (with `:date`, `:name` and `:reason`): each model that shows its note names its own. */
    protected function voidedNoteKey(): string
    {
        throw new LogicException(static::class.' names no voided note.');
    }
}
