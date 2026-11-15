<?php

declare(strict_types=1);

namespace App\Platform\Notifications;

use App\Platform\Identity\Phone;
use InvalidArgumentException;

/**
 * Whom one notification goes to, as the sending module saw them: what they are (`guardian`, `staff`), their record's
 * id, and the contacts to reach them on. Platform never reads a module's model; the module builds this.
 */
final readonly class Recipient
{
    /**
     * @param  string|null  $phone  E.164 (`+975XXXXXXXX`), as stored
     */
    public function __construct(
        public string $kind,
        public string $id,
        public ?string $phone = null,
        public ?string $email = null,
    ) {
        if ($kind === '') {
            throw new InvalidArgumentException('A recipient needs a kind.');
        }

        if ($phone !== null && Phone::normalize($phone) !== $phone) {
            throw new InvalidArgumentException('A recipient\'s phone must be stored E.164.');
        }
    }
}
