<?php

declare(strict_types=1);

namespace App\Platform\Ui;

use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Table\Column;
use DateTimeInterface;

/**
 * "Voided on 16 Nov 2026 by Karma Choden: The cheque bounced": how a voided document's page and its VOID copy say so,
 * the day in the school's time zone. Each module gives its own message key (with `:date`, `:name` and `:reason`).
 */
final readonly class VoidedNote
{
    public function __construct(private SchoolClock $clock) {}

    /** The note, or null while the document stands ($voidedAt null). */
    public function of(?DateTimeInterface $voidedAt, ?string $voidedBy, ?string $reason, string $messageKey): ?string
    {
        if ($voidedAt === null) {
            return null;
        }

        return (string) __($messageKey, [
            'date' => $this->clock->local($voidedAt)->translatedFormat(Column::DATE_FORMAT),
            'name' => $voidedBy ?? '',
            'reason' => (string) $reason,
        ]);
    }
}
