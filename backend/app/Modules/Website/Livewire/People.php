<?php

declare(strict_types=1);

namespace App\Modules\Website\Livewire;

use App\Modules\Website\Actions\DeletePeopleGroup;
use App\Modules\Website\Actions\DeletePerson;
use App\Modules\Website\Actions\ReorderPeople;
use App\Modules\Website\Actions\ReorderPeopleGroups;
use App\Modules\Website\Actions\RetryPublicPhoto;
use App\Modules\Website\Actions\SavePeopleGroup;
use App\Modules\Website\Actions\SavePerson;
use App\Modules\Website\Models\WebsitePeopleGroup;
use App\Modules\Website\Models\WebsitePerson;
use App\Modules\Website\Models\WebsitePhoto;
use App\Modules\Website\Photos\PhotoUrls;
use App\Modules\Website\Site\SiteContext;
use App\Modules\Website\Site\SiteUrls;
use App\Modules\Website\WebsitePermission;
use App\Platform\Files\PublicImages;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * `/website/people`: Our People on the About page (website plan W10). The groups in the page's order (added by name,
 * renamed, moved up or down, an empty one deleted once confirmed), each with its people in order (added, edited,
 * moved, deleted once confirmed). A person without a name is kept for staff to fill in and marked as hidden from the
 * website. A named person's photo that should be on the website and is not (its copies never written) is marked, with
 * "Try again". Every write re-checks website.manage first (the route checks it too, plan N22) and goes through an
 * Action; a group or person is found only in this school.
 */
#[Layout('ui::layouts.school')]
class People extends Component
{
    use HandlesFieldErrors, RequiresPermission, WithFileUploads;

    /** Every method the screen writes through (ScreenPermissionsTest's form walk calls each with no arguments). */
    public const array SUBMITS = ['addGroup', 'renameGroup', 'moveGroup', 'deleteGroup', 'savePerson', 'movePerson', 'deletePerson', 'retryPhoto'];

    /** The new group's name. */
    public string $groupName = '';

    /** @var array<string, string> each group's name as typed, by its id */
    public array $groupNames = [];

    /** Where a refusal of a rename, a move, a delete or a Try again shows, above the groups. */
    public string $listError = '';

    /** Whether the person form is open (adding, or editing $editingPersonId). */
    public bool $personOpen = false;

    /** The person being edited; null while adding one. */
    #[Locked]
    public ?string $editingPersonId = null;

    public string $personName = '';

    public string $personRole = '';

    /** The id of the group the person is in, as chosen (looked up in this school only, on save). */
    public string $personGroup = '';

    /** A new photo while it is being chosen; null keeps the one the person has. */
    public ?TemporaryUploadedFile $personPhoto = null;

    /** Ticked: the photo the person has is taken off. */
    public bool $removePhoto = false;

    /** The group whose delete is being confirmed. */
    #[Locked]
    public ?string $deletingGroupId = null;

    /** The person whose delete is being confirmed. */
    #[Locked]
    public ?string $deletingPersonId = null;

    public function mount(): void
    {
        $this->requirePermission(WebsitePermission::MANAGE);
        $this->loadGroupNames();
    }

    /** Adds a group by its name, last in the order. */
    public function addGroup(): void
    {
        $this->requirePermission(WebsitePermission::MANAGE);

        $group = $this->handleFieldErrors(fn (): WebsitePeopleGroup => app(SavePeopleGroup::class)->handle(null, $this->groupName), fields: ['name' => 'groupName']);
        if ($group !== null) {
            $this->groupName = '';
            $this->groupNames[$group->id] = $group->name;
            $this->showSaved(__('website.people.group_added', ['name' => $group->name]));
        }
    }

    public function renameGroup(string $groupId = ''): void
    {
        $this->requirePermission(WebsitePermission::MANAGE);
        $group = $this->group($groupId);

        $saved = $this->handleFieldErrors(fn (): WebsitePeopleGroup => app(SavePeopleGroup::class)->handle($group, $this->groupNames[$group->id] ?? ''), fields: ['name' => "groupNames.{$group->id}"]);
        if ($saved !== null) {
            $this->groupNames[$saved->id] = $saved->name;
            $this->showSaved(__('website.people.group_saved', ['name' => $saved->name]));
        }
    }

    /** Moves a group one place up or down ($direction `up` or `down`). */
    public function moveGroup(string $groupId = '', string $direction = ''): void
    {
        $this->requirePermission(WebsitePermission::MANAGE);
        $group = $this->group($groupId);

        $ids = OneStep::move(array_values(array_map(fn (WebsitePeopleGroup $each): string => $each->id, $this->groups()->all())), $group->id, $direction);
        if ($ids !== null) {
            $this->attempt(fn () => app(ReorderPeopleGroups::class)->handle($ids), fields: ['groups' => 'listError']);
        }
    }

    /** Asks to confirm the delete of a group (deleteGroup() does it). */
    public function askDeleteGroup(string $groupId = ''): void
    {
        $this->requirePermission(WebsitePermission::MANAGE);
        $this->deletingGroupId = $this->group($groupId)->id;
    }

    public function cancelDeleteGroup(): void
    {
        $this->deletingGroupId = null;
    }

    /** Deletes the group asked about (askDeleteGroup), when no one is in it; otherwise says why it is kept. */
    public function deleteGroup(): void
    {
        $this->requirePermission(WebsitePermission::MANAGE);
        if ($this->deletingGroupId === null) {
            return; // Nothing asked about: a second Confirm after the first did its work.
        }
        $group = $this->group($this->deletingGroupId);
        $this->deletingGroupId = null;

        if ($this->attempt(fn () => app(DeletePeopleGroup::class)->handle($group), fields: ['group' => 'listError'])) {
            unset($this->groupNames[$group->id]);
            if ($this->personGroup === $group->id) {
                $this->resetPersonForm();
            }
            $this->showSaved(__('website.people.group_deleted', ['name' => $group->name]));
        }
    }

    /** Opens the person form to add a person to a group. */
    public function newPerson(string $groupId = ''): void
    {
        $this->requirePermission(WebsitePermission::MANAGE);
        $this->resetPersonForm();
        $this->personGroup = $this->group($groupId)->id;
        $this->personOpen = true;
    }

    /** Opens the person form on a person, filled from them as stored. */
    public function editPerson(string $personId = ''): void
    {
        $this->requirePermission(WebsitePermission::MANAGE);
        $person = $this->person($personId);
        $this->resetPersonForm();
        $this->editingPersonId = $person->id;
        $this->personName = $person->name ?? '';
        $this->personRole = $person->role;
        $this->personGroup = $person->group_id;
        $this->personOpen = true;
    }

    public function cancelPerson(): void
    {
        $this->resetPersonForm();
    }

    /** Saves the person form: a new person, or the one being edited. */
    public function savePerson(): void
    {
        $this->requirePermission(WebsitePermission::MANAGE);
        $person = $this->editingPersonId === null ? null : $this->person($this->editingPersonId);
        $group = $this->group($this->personGroup);

        $saved = $this->handleFieldErrors(fn (): WebsitePerson => app(SavePerson::class)->handle($person, $group, [
            'name' => $this->personName,
            'role' => $this->personRole,
            'photo' => $this->personPhoto,
            'remove_photo' => $this->removePhoto,
        ]), fields: ['name' => 'personName', 'role' => 'personRole', 'photo' => 'personPhoto']);

        if ($saved !== null) {
            $this->resetPersonForm();
            $this->showSaved(__('website.people.saved', ['name' => $saved->name ?? $saved->role]));
        }
    }

    /** Moves a person one place up or down ($direction `up` or `down`) in their group. */
    public function movePerson(string $personId = '', string $direction = ''): void
    {
        $this->requirePermission(WebsitePermission::MANAGE);
        $person = $this->person($personId);
        $group = $this->group($person->group_id);

        $ids = OneStep::move(array_values(WebsitePerson::query()->where('group_id', $group->id)->orderBy('position')->orderBy('id')->get()->map(fn (WebsitePerson $each): string => $each->id)->all()), $person->id, $direction);
        if ($ids !== null) {
            $this->attempt(fn () => app(ReorderPeople::class)->handle($group, $ids), fields: ['people' => 'listError']);
        }
    }

    /** Asks to confirm the delete of a person (deletePerson() does it). */
    public function askDeletePerson(string $personId = ''): void
    {
        $this->requirePermission(WebsitePermission::MANAGE);
        $this->deletingPersonId = $this->person($personId)->id;
    }

    public function cancelDeletePerson(): void
    {
        $this->deletingPersonId = null;
    }

    /** Deletes the person asked about (askDeletePerson) with their photo's public copies and row; the original stays. */
    public function deletePerson(): void
    {
        $this->requirePermission(WebsitePermission::MANAGE);
        if ($this->deletingPersonId === null) {
            return; // Nothing asked about: a second Confirm after the first did its work.
        }
        $person = $this->person($this->deletingPersonId);
        $this->deletingPersonId = null;

        if ($this->attempt(fn () => app(DeletePerson::class)->handle($person), fields: ['photo' => 'listError'])) {
            if ($this->editingPersonId === $person->id) {
                $this->resetPersonForm();
            }
            $this->showSaved(__('website.people.deleted', ['name' => $person->name ?? $person->role]));
        }
    }

    /** Queues again the public copies of a named person's photo that should be on the website and is not. */
    public function retryPhoto(string $personId = ''): void
    {
        $this->requirePermission(WebsitePermission::MANAGE);
        $person = $this->person($personId);
        $photo = $person->photo_id === null ? throw new ModelNotFoundException : WebsitePhoto::query()->findOrFail($person->photo_id);

        if ($this->attempt(fn () => app(RetryPublicPhoto::class)->handle($photo), fields: ['photo' => 'listError'])) {
            $this->showSaved(__('website.photo_panel.retried'));
        }
    }

    private function resetPersonForm(): void
    {
        $this->personOpen = false;
        $this->editingPersonId = null;
        $this->personName = '';
        $this->personRole = '';
        $this->personGroup = '';
        $this->personPhoto = null;
        $this->removePhoto = false;
        $this->resetErrorBag(['personName', 'personRole', 'personPhoto']);
    }

    private function loadGroupNames(): void
    {
        foreach ($this->groups() as $group) {
            $this->groupNames[$group->id] = $group->name;
        }
    }

    private function group(string $groupId): WebsitePeopleGroup
    {
        return WebsitePeopleGroup::query()->whereKey($groupId)->firstOrFail();
    }

    private function person(string $personId): WebsitePerson
    {
        return WebsitePerson::query()->whereKey($personId)->firstOrFail();
    }

    /** @return Collection<int, WebsitePeopleGroup> the groups in the page's order */
    private function groups(): Collection
    {
        return WebsitePeopleGroup::query()->orderBy('position')->orderBy('id')->get();
    }

    /**
     * The groups in order, each with its people in order, and each person's thumbnail (the smallest public copy once
     * written, else a short-lived private link) and whether their photo should be on the site and is not.
     *
     * @return list<array{group: WebsitePeopleGroup, people: list<array{person: WebsitePerson, url: ?string, stuck: bool}>}>
     */
    private function rows(): array
    {
        $urls = app(PhotoUrls::class);
        $groups = WebsitePeopleGroup::query()
            ->with(['people' => fn ($query) => $query->with('photo.file')->orderBy('position')->orderBy('id')])
            ->orderBy('position')->orderBy('id')->get();

        return array_values($groups->map(fn (WebsitePeopleGroup $group): array => [
            'group' => $group,
            'people' => array_values($group->people->map(fn (WebsitePerson $person): array => [
                'person' => $person,
                'url' => $person->photo === null ? null : ($urls->public($person->photo, min(PublicImages::WIDTHS)) ?? $urls->preview($person->photo)),
                'stuck' => $person->name !== null && $person->photo !== null && $person->photo->public && $person->photo->public_at === null,
            ])->all()),
        ])->all());
    }

    public function render(): View
    {
        $deleting = $this->deletingPersonId === null ? null : WebsitePerson::query()->whereKey($this->deletingPersonId)->first();
        $deletingGroup = $this->deletingGroupId === null ? null : WebsitePeopleGroup::query()->whereKey($this->deletingGroupId)->first();
        $editing = $this->editingPersonId === null ? null : WebsitePerson::query()->whereKey($this->editingPersonId)->first();
        $rows = $this->rows();

        return view('website::livewire.people', [
            'rows' => $rows,
            'groupOptions' => array_column(array_map(fn (array $row): array => [$row['group']->id, $row['group']->name], $rows), 1, 0),
            'deleting' => $deleting,
            'deletingGroup' => $deletingGroup,
            'hasPhoto' => $editing?->photo_id !== null,
            'siteUrl' => (new SiteUrls(SiteContext::forPreview(app(CurrentSchool::class))))->to('about'),
        ])->title(__('website.people.title'));
    }
}
