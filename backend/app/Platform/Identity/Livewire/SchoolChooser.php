<?php

declare(strict_types=1);

namespace App\Platform\Identity\Livewire;

use App\Platform\Identity\Models\User;
use App\Platform\Identity\StaffSchools;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Component;

/** `/schools`: the schools whose staff web the signed-in user may open (StaffSchools), one link each. */
#[Layout('ui::layouts.guest')]
final class SchoolChooser extends Component
{
    public function render(): View
    {
        $user = Auth::guard('web')->user();
        $schools = $user instanceof User ? app(StaffSchools::class)->for($user) : [];

        return view('identity::livewire.school-chooser', ['schools' => $schools])->title(__('identity.web.choose_title'));
    }
}
