<?php

declare(strict_types=1);

namespace App\Platform\Identity\Livewire;

use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/** `/not-linked`: signed in, but staff at no school. Parents and students use the mobile app. */
#[Layout('ui::layouts.guest')]
final class NotLinked extends Component
{
    public function render(): View
    {
        return view('identity::livewire.not-linked')->title(__('identity.web.not_linked_title'));
    }
}
