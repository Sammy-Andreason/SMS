<?php

declare(strict_types=1);

namespace App\Modules\Website\Livewire\Events;

use App\Modules\Website\Actions\SaveEvent;
use App\Modules\Website\Actions\SaveEventWriteUp;
use App\Modules\Website\EventType;
use App\Modules\Website\Livewire\PhotoPanel;
use App\Modules\Website\Models\WebsiteEvent;
use App\Modules\Website\Site\SiteContext;
use App\Modules\Website\Site\SiteUrls;
use App\Modules\Website\WebsitePermission;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * `/website/events/new` and `/website/events/{event}/edit`: a website event (website plan W7): title, first and last
 * day, time (blank: all day), place, type and a short note, saved through SaveEvent (a new event then opens here, to
 * add its photos). Once saved, the photo panel (PhotoPanel: several photos uploaded at once, moved up or down, a cover
 * picked, each described and captioned, deleted with a confirm) and the write-up (the safe text format). A published
 * event stays published, so every change is live at once; the form links to it on the site and to its preview. Every
 * write re-checks website.manage first, and touches only this event's photos. Publish, Unpublish and Delete are on
 * the list.
 */
#[Layout('ui::layouts.school')]
class Form extends Component
{
    use HandlesFieldErrors, PhotoPanel, RequiresPermission, WithFileUploads;

    /** Every method the screen writes through (ScreenPermissionsTest's form walk calls each with no arguments). */
    public const array SUBMITS = ['save', 'saveWriteUp', 'uploadPhotos', 'savePhoto', 'movePhoto', 'setCover', 'retryPhoto', 'deletePhoto'];

    #[Locked]
    public ?string $recordId = null;

    public string $title = '';

    public string $startsOn = '';

    public string $endsOn = '';

    public string $startsAt = '';

    public string $place = '';

    public string $type = 'school';

    public string $note = '';

    public string $writeUp = '';

    public function mount(?WebsiteEvent $event = null): void
    {
        $this->requirePermission(WebsitePermission::MANAGE);

        if ($event?->exists) {
            $this->recordId = $event->id;
            $this->title = $event->title;
            $this->startsOn = $event->starts_on->toDateString();
            $this->endsOn = $event->ends_on?->toDateString() ?? '';
            $this->startsAt = $event->starts_at === null ? '' : substr($event->starts_at, 0, 5);
            $this->place = $event->place ?? '';
            $this->type = $event->type->value;
            $this->note = $event->note ?? '';
            $this->writeUp = $event->write_up_source ?? '';
            $this->loadPhotoText();
        }
    }

    public function save(): void
    {
        $this->requirePermission(WebsitePermission::MANAGE);
        $event = $this->recordId === null ? null : $this->event();

        $saved = $this->handleFieldErrors(fn (): WebsiteEvent => app(SaveEvent::class)->handle($event, [
            'title' => $this->title,
            'starts_on' => $this->startsOn,
            'ends_on' => $this->endsOn,
            'starts_at' => $this->startsAt,
            'place' => $this->place,
            'type' => $this->type,
            'note' => $this->note,
        ]));

        if ($saved === null) {
            return;
        }
        if ($event === null) {
            // A new event opens its own page, where its photos and write-up are added.
            $this->finishSave(__('website.events.saved', ['title' => $saved->title]), 'website.events.edit', ['event' => $saved->id]);

            return;
        }
        $this->showSaved(__('website.events.saved', ['title' => $saved->title]));
    }

    public function saveWriteUp(): void
    {
        $this->requirePermission(WebsitePermission::MANAGE);
        $event = $this->event();

        if ($this->attempt(fn () => app(SaveEventWriteUp::class)->handle($event, $this->writeUp))) {
            $this->showSaved(__('website.events.write_up_saved'));
        }
    }

    private function event(): WebsiteEvent
    {
        abort_if($this->recordId === null, 404);

        return WebsiteEvent::query()->whereKey($this->recordId)->firstOrFail();
    }

    private function photoOwner(): WebsiteEvent
    {
        return $this->event();
    }

    public function render(): View
    {
        $school = app(CurrentSchool::class)->require();
        $event = $this->recordId === null ? null : $this->event();
        $title = $event === null ? __('website.events.add') : __('website.events.edit', ['title' => $event->title]);

        return view('website::livewire.events.form', [
            // Not `title`: the public $title (the item's title field) would shadow it in the view.
            'heading' => $title,
            'types' => array_combine(array_column(EventType::cases(), 'value'), array_map(fn (EventType $type): string => $type->label(), EventType::cases())),
            'panelPhotos' => $event === null ? [] : $this->panelPhotoRows(),
            // The event on the site (its public address), once published; its preview, once saved.
            'siteUrl' => $event !== null && $event->isPublished() ? (new SiteUrls(SiteContext::forPreview(app(CurrentSchool::class))))->to('events.show', ['slug' => $event->slug]) : null,
            'previewUrl' => $event === null ? null : route('website.preview.event', ['school' => $school, 'event' => $event]),
            'backUrl' => route('website.events', ['school' => $school]),
        ])->title($title);
    }
}
