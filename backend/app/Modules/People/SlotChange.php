<?php

declare(strict_types=1);

namespace App\Modules\People;

/**
 * What a change to the name or a contact of a filled guardian slot is (Task 22, GuardianChangeToConfirm's answer),
 * about the link $linkId that was in the slot when it was asked: a correction to the same person, or a different
 * person, who replaces the one in the slot, ended with $reason.
 */
final readonly class SlotChange
{
    private function __construct(public string $linkId, public ?string $reason) {}

    public static function correction(string $linkId): self
    {
        return new self($linkId, null);
    }

    public static function replacement(string $linkId, string $reason): self
    {
        return new self($linkId, $reason);
    }

    public function replaces(): bool
    {
        return $this->reason !== null;
    }
}
