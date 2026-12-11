<?php

declare(strict_types=1);

namespace App\Modules\Website\Livewire;

use App\Modules\Website\Actions\LoadStartingContent;
use App\Modules\Website\Actions\SwitchWebsiteOn;
use App\Modules\Website\Queries\WebsiteContent;
use App\Modules\Website\WebsitePermission;
use App\Platform\Settings\SchoolModules;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * `/website/start`: the page that switches the school's website on (switch.startRoute), as Banking's start page.
 * Never switched, one button switches it on (SwitchWebsiteOn, which loads the starting content); once on, it says so
 * and links the website's screens. On and holding nothing (switched on by the school admin from the Settings modules
 * screen, which loads nothing), it offers "Load the starting content" (LoadStartingContent, W12), but only to the school
 * the content belongs to (LoadStartingContent::isFor, WR100): any other school is told its website starts empty. Switched off by the
 * school admin, it says only they switch it back on. website.manage, re-checked on every write.
 */
#[Layout('ui::layouts.school')]
class Start extends Component
{
    use HandlesFieldErrors, RequiresPermission;

    /** The writes besides save() (ScreenPermissionsTest's form walk). */
    public const array SUBMITS = ['load'];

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

    public function load(): void
    {
        $this->requirePermission(WebsitePermission::MANAGE);

        if ($this->attempt(fn () => app(LoadStartingContent::class)->handle())) {
            $this->finishSave(__('website.start.loaded'), 'website.start');
        }
    }

    public function render(): View
    {
        $modules = app(SchoolModules::class);

        $on = $modules->isOn('website');

        return view('website::livewire.start', [
            'on' => $on,
            // The starting content is this school's to load (WR100); any other school's website starts empty.
            'starting' => LoadStartingContent::isFor(app(CurrentSchool::class)->require()),
            // On with nothing in it: the starting content is offered.
            'empty' => $on && app(WebsiteContent::class)->isEmpty(),
            // Switched on once and off since (a school_modules row with no date): only the school admin switches back.
            'switchedOff' => $modules->row('website') !== null && ! $modules->isOn('website'),
        ])->title(__('website.start.title'));
    }
}
