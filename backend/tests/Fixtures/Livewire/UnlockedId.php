<?php

declare(strict_types=1);

namespace Tests\Fixtures\Livewire;

use Livewire\Attributes\Locked;
use Livewire\Component;

/** Canary: a public id property a client could rewrite. `$guardedId` is the locked control. */
class UnlockedId extends Component
{
    public string $studentId = '';

    #[Locked]
    public string $guardedId = '';

    public function render(): string
    {
        return '<div></div>';
    }
}
