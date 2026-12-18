<?php

declare(strict_types=1);

namespace App\Platform\Ui\Livewire;

use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\Role;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\HomeCards;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * `/s/{school:slug}`: the school's home in the staff web: the cards of the modules on that the viewer may see
 * (HomeCards; Fees' Needs attention counts for the accountant, C12), or a placeholder while there are none: for a
 * facilitator, that their daily screens are in the phone app (browser test M20).
 */
#[Layout('ui::layouts.school')]
final class SchoolHome extends Component
{
    public function render(): View
    {
        $access = AccessContext::current();

        return view('ui::livewire.school-home', [
            'school' => app(CurrentSchool::class)->require(),
            'cards' => $access === null ? [] : app(HomeCards::class)->for($access),
            'facilitator' => $access !== null && $access->has(Role::Facilitator),
        ])->title(__('ui.nav.home'));
    }
}
