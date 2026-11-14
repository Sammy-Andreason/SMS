<?php

declare(strict_types=1);

namespace App\Platform\Owner\Livewire;

use App\Platform\Owner\Actions\CreateSchool as CreateSchoolAction;
use App\Platform\Owner\Http\EnsurePlatformOwner;
use App\Platform\Tenancy\Models\School;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * `/owner/schools/create`: a new school's name, web address, timezone and first school admin (CreateSchool). The
 * admin needs an email or a phone: that is how they sign in. No user is made here.
 */
#[Layout('owner::layouts.owner')]
class CreateSchool extends Component
{
    use HandlesFieldErrors;

    public string $name = '';

    public string $slug = '';

    public string $timezone = 'Asia/Thimphu';

    public string $adminName = '';

    public string $adminEmail = '';

    public string $adminPhone = '';

    public function mount(): void
    {
        abort_unless(EnsurePlatformOwner::isOwner(), 403);
    }

    public function save(): void
    {
        abort_unless(EnsurePlatformOwner::isOwner(), 403);

        $school = $this->handleFieldErrors(fn (): School => app(CreateSchoolAction::class)->handle(
            $this->name, $this->slug, $this->timezone, $this->adminName, $this->adminEmail, $this->adminPhone,
        ));

        if ($school === null) {
            return;
        }

        session()->flash('status', __('owner.school.created', ['name' => $school->name]));
        $this->redirectRoute('owner.schools');
    }

    public function render(): View
    {
        return view('owner::livewire.create-school', ['backUrl' => route('owner.schools')])->title(__('owner.school.add'));
    }
}
