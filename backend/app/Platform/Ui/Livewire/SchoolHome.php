<?php

declare(strict_types=1);

namespace App\Platform\Ui\Livewire;

use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/** `/s/{school:slug}`: the school's home in the staff web. A placeholder dashboard until the stages fill it. */
#[Layout('ui::layouts.school')]
final class SchoolHome extends Component
{
    public function render(): View
    {
        return view('ui::livewire.school-home', ['school' => app(CurrentSchool::class)->require()])->title(__('ui.nav.home'));
    }
}
