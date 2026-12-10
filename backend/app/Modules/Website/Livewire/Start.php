<?php

declare(strict_types=1);

namespace App\Modules\Website\Livewire;

use App\Modules\Website\Actions\SwitchWebsiteOn;
use App\Modules\Website\WebsitePermission;
use App\Platform\Settings\SchoolModules;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * `/website/start`: the page that switches the school's website on (switch.startRoute), as Banking's start page.
 * Never switched, one button switches it on (SwitchWebsiteOn); once on, it says so (later tasks link the website's
 * screens here). Switched off by the school admin, it says only they switch it back on. website.manage, re-checked on
 * every write.
 */
#[Layout('ui::layouts.school')]
class Start extends Component
{
    use HandlesFieldErrors, RequiresPermission;

    public function mount(): void
    {
        $this->requirePermission(WebsitePermission::MANAGE);
    }

    public function save(): void
    {
        $this->requirePermission(WebsitePermission::MANAGE);

        if ($this->attempt(fn () => app(SwitchWebsiteOn::class)->handle())) {
            $this->finishSave(__('website.start.saved'), 'website.start');
        }
    }

    public function render(): View
    {
        $modules = app(SchoolModules::class);

        return view('website::livewire.start', [
            'on' => $modules->isOn('website'),
            // Switched on once and off since (a school_modules row with no date): only the school admin switches back.
            'switchedOff' => $modules->row('website') !== null && ! $modules->isOn('website'),
        ])->title(__('website.start.title'));
    }
}
