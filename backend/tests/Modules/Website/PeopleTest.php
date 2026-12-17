<?php

declare(strict_types=1);

use App\Modules\Website\Actions\DeletePeopleGroup;
use App\Modules\Website\Actions\DeletePerson;
use App\Modules\Website\Actions\DeletePhoto;
use App\Modules\Website\Actions\ReorderAlbums;
use App\Modules\Website\Actions\ReorderPeople;
use App\Modules\Website\Actions\ReorderPeopleGroups;
use App\Modules\Website\Actions\SaveAlbum;
use App\Modules\Website\Actions\SavePeopleGroup;
use App\Modules\Website\Actions\SavePerson;
use App\Modules\Website\Jobs\WritePhotoRenditions;
use App\Modules\Website\Livewire\People;
use App\Modules\Website\Models\WebsitePeopleGroup;
use App\Modules\Website\Models\WebsitePerson;
use App\Modules\Website\Models\WebsitePhoto;
use App\Modules\Website\Queries\PublicSite;
use App\Modules\Website\Queries\WebsiteContent;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\Role;
use App\Platform\Files\Models\StoredFile;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\LockOrder;
use Tests\Support\Website;

/**
 * Our People on the staff side (website plan W10): groups (board, management, facilitators) and the people in them,
 * each in the order the About page shows them. A person without a name is kept for staff to fill in and hidden from
 * the public, photo included; a named person's photo has public copies, removed when it is replaced or removed, when
 * the person is deleted, and when the name is cleared (Review Focus 5: asserted on the public disk).
 */
afterEach(function (): void {
    ActsInSchool::none();
});

dataset('site modes', ['host', 'slug']);

/** A school with the website on, and a principal of it (website.manage) signed in. */
function peopleEditor(string $domain = 'hillview.test'): School
{
    $school = Website::school($domain);
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Principal));

    return $school;
}

/**
 * SavePerson's input with $overrides.
 *
 * @param  array<string, mixed>  $overrides
 * @return array{name: ?string, role: string, photo: ?UploadedFile, remove_photo: bool}
 */
function personInput(array $overrides = []): array
{
    /** @var array{name: ?string, role: string, photo: ?UploadedFile, remove_photo: bool} */
    return ['name' => 'Karma Dorji', 'role' => 'Chairperson', 'photo' => null, 'remove_photo' => false, ...$overrides];
}

function peopleRefusal(callable $callback): FieldError
{
    try {
        $callback();
    } catch (FieldError $e) {
        return $e;
    }

    throw new LogicException('Expected a FieldError.');
}

/** @return list<string> the names of $group's people in order (a nameless one as its role in brackets) */
function peopleOrder(WebsitePeopleGroup $group): array
{
    return array_values(WebsitePerson::query()->where('group_id', $group->id)->orderBy('position')->orderBy('id')->get()
        ->map(fn (WebsitePerson $person): string => $person->name ?? '['.$person->role.']')->all());
}

/** @return list<string> the group names in order */
function groupOrder(): array
{
    return array_values(WebsitePeopleGroup::query()->orderBy('position')->orderBy('id')->get()->map(fn (WebsitePeopleGroup $group): string => $group->name)->all());
}

it('adds, renames and orders the three groups, and people within them', function (): void {
    peopleEditor();

    $board = app(SavePeopleGroup::class)->handle(null, ' Board members ');
    $management = app(SavePeopleGroup::class)->handle(null, 'Management');
    $facilitators = app(SavePeopleGroup::class)->handle(null, 'Facilitators');
    expect(groupOrder())->toBe(['Board members', 'Management', 'Facilitators']);

    app(SavePeopleGroup::class)->handle($management, 'Management team');
    app(ReorderPeopleGroups::class)->handle([$facilitators->id, $board->id, $management->id]);
    expect(groupOrder())->toBe(['Facilitators', 'Board members', 'Management team']);

    // A group name is required, at most 100 characters; a reorder needs every group once.
    foreach ([['  ', 'website.people.group_name_required'], [str_repeat('a', 101), 'website.people.group_name_too_long']] as [$name, $key]) {
        $refused = peopleRefusal(fn () => app(SavePeopleGroup::class)->handle(null, $name));
        expect([$refused->field, $refused->messageKey])->toBe(['name', $key])
            ->and($refused->message())->not->toBe($key);
    }
    foreach ([[$board->id, $management->id], [$board->id, $board->id, $management->id], []] as $ids) {
        $refused = peopleRefusal(fn () => app(ReorderPeopleGroups::class)->handle($ids));
        expect([$refused->field, $refused->messageKey])->toBe(['groups', 'website.people.groups_reorder_mismatch']);
    }

    // People join their group last; a reorder within it needs its own people, each once.
    $chair = app(SavePerson::class)->handle(null, $board, personInput(['name' => ' Karma Dorji ']));
    $member = app(SavePerson::class)->handle(null, $board, personInput(['name' => null, 'role' => 'Board Member']));
    $third = app(SavePerson::class)->handle(null, $board, personInput(['name' => 'Pema Lhamo', 'role' => 'Board Member']));
    expect(peopleOrder($board))->toBe(['Karma Dorji', '[Board Member]', 'Pema Lhamo'])
        ->and($member->name)->toBeNull();

    app(ReorderPeople::class)->handle($board, [$third->id, $chair->id, $member->id]);
    expect(peopleOrder($board))->toBe(['Pema Lhamo', 'Karma Dorji', '[Board Member]']);
    $refused = peopleRefusal(fn () => app(ReorderPeople::class)->handle($board, [$third->id, $chair->id]));
    expect([$refused->field, $refused->messageKey])->toBe(['people', 'website.people.reorder_mismatch']);

    // Moved to another group: it goes last there, and leaves the first group's order intact.
    $head = app(SavePerson::class)->handle(null, $management, personInput(['name' => 'Sonam Choden', 'role' => 'Principal']));
    app(SavePerson::class)->handle($chair, $management, personInput(['name' => 'Karma Dorji', 'role' => 'Founder']));
    expect(peopleOrder($management))->toBe(['Sonam Choden', 'Karma Dorji'])
        ->and(peopleOrder($board))->toBe(['Pema Lhamo', '[Board Member]'])
        ->and($chair->refresh()->role)->toBe('Founder')
        ->and($head->group_id)->toBe($management->id);

    // A role is required; name and role at most 120 characters.
    foreach ([
        [['role' => '  '], 'role', 'website.people.role_required'],
        [['role' => str_repeat('a', 121)], 'role', 'website.people.role_too_long'],
        [['name' => str_repeat('a', 121)], 'name', 'website.people.name_too_long'],
    ] as [$overrides, $field, $key]) {
        $refused = peopleRefusal(fn () => app(SavePerson::class)->handle(null, $board, personInput($overrides)));
        expect([$refused->field, $refused->messageKey])->toBe([$field, $key])
            ->and($refused->message())->not->toBe($key);
    }

    // Each write is audited on its row.
    expect(AuditEvent::query()->where('subject_id', $management->id)->orderBy('id')->pluck('action')->all())->toBe(['website.people_group.created', 'website.people_group.updated', 'website.people_group.updated'])
        ->and(AuditEvent::query()->where('subject_id', $chair->id)->orderBy('id')->pluck('action')->unique()->values()->all())->toBe(['website.person.created', 'website.person.updated']);
});

it('hides a person without a name from the public, and shows them once named', function (string $mode): void {
    $school = peopleEditor();
    $board = app(SavePeopleGroup::class)->handle(null, 'Board members');
    $empty = app(SavePeopleGroup::class)->handle(null, 'Advisers');
    $nameless = app(SavePerson::class)->handle(null, $board, personInput(['name' => null, 'role' => 'Board Member', 'photo' => Website::jpeg('board.jpg')]));
    app(SavePerson::class)->handle(null, $empty, personInput(['name' => '  ', 'role' => 'Adviser']));

    // Nobody named yet: no group shows, and the nameless person's photo has no public copies.
    expect(app(PublicSite::class)->peopleGroups())->toBeEmpty()
        ->and(WebsitePhoto::query()->findOrFail($nameless->photo_id)->public)->toBeFalse();
    Website::publicDisk()->assertMissing(Website::copies(WebsitePhoto::query()->findOrFail($nameless->photo_id)));
    $named = app(SavePerson::class)->handle(null, $board, personInput(['name' => 'Karma Dorji', 'role' => 'Chairperson']));
    ActsInSchool::none();

    $html = (string) http()->get(siteUrl($school, $mode, '/about'))->assertOk()
        ->assertSeeInOrder(['<div class="people-group reveal">', '<h3 class="people-group-head">Board members</h3>', '<div class="people-grid">', '<div class="person">', '<strong>Karma Dorji</strong><br><small>Chairperson</small>'], false)
        ->getContent();
    expect($html)->not->toContain('Board Member')
        ->and($html)->not->toContain('Advisers')
        ->and(substr_count($html, '<div class="person">'))->toBe(1);

    // Named: the person shows, with their photo once its copies are written; the group shows in its place.
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Principal));
    app(SavePerson::class)->handle($nameless, $board, personInput(['name' => 'Pema Lhamo', 'role' => 'Board Member']));
    $photo = WebsitePhoto::query()->findOrFail($nameless->refresh()->photo_id);
    Website::publicDisk()->assertExists(Website::copies($photo));
    $groups = app(PublicSite::class)->peopleGroups();
    expect($groups->pluck('name')->all())->toBe(['Board members'])
        ->and($groups->first()?->people->pluck('name')->all())->toBe(['Pema Lhamo', 'Karma Dorji'])
        ->and($named->photo_id)->toBeNull();
    ActsInSchool::none();

    http()->get(siteUrl($school, $mode, '/about'))->assertOk()
        ->assertSeeInOrder(['<div class="person">', 'class="photo photo--round has-img" role="img" aria-label="Pema Lhamo"', '/480.jpg', '<strong>Pema Lhamo</strong><br><small>Board Member</small>', '<strong>Karma Dorji</strong>'], false);
})->with('site modes');

it('shows a blank circle, hidden from screen readers, for a named person without a photo, so names line up', function (string $mode): void {
    $school = peopleEditor();
    $board = app(SavePeopleGroup::class)->handle(null, 'Board members');
    app(SavePerson::class)->handle(null, $board, personInput(['name' => 'Pema Lhamo', 'role' => 'Board Member', 'photo' => Website::jpeg('board.jpg')]));
    app(SavePerson::class)->handle(null, $board, personInput(['name' => 'Karma Dorji', 'role' => 'Chairperson']));
    ActsInSchool::none();

    $blank = '<div class="photo photo--round photo--blank" aria-hidden="true"></div>';
    $html = (string) http()->get(siteUrl($school, $mode, '/about'))->assertOk()
        ->assertSeeInOrder([
            '<div class="person">', 'class="photo photo--round has-img" role="img" aria-label="Pema Lhamo"', '<strong>Pema Lhamo</strong>',
            '<div class="person">', $blank, '<strong>Karma Dorji</strong>',
        ], false)
        ->getContent();
    expect(substr_count($html, 'photo--blank'))->toBe(1);
})->with('site modes');

it('copies a named person\'s photo to the public disk and removes every width on replace, on remove, on DeletePerson and when the name is cleared', function (): void {
    peopleEditor();
    $disk = Website::publicDisk();
    $group = app(SavePeopleGroup::class)->handle(null, 'Management team');

    // Named with a photo: published at once, its alt the name.
    $person = app(SavePerson::class)->handle(null, $group, personInput(['photo' => Website::jpeg('first.jpg')]));
    $first = WebsitePhoto::query()->findOrFail($person->photo_id);
    expect([$first->alt, $first->public, $first->album_id, $first->event_id])->toBe(['Karma Dorji', true, null, null]);
    $disk->assertExists(Website::copies($first));

    // Replaced: the new one is public, the old one loses every width and its row; its stored original stays.
    app(SavePerson::class)->handle($person, $group, personInput(['photo' => Website::jpeg('second.jpg')]));
    $second = WebsitePhoto::query()->findOrFail($person->refresh()->photo_id);
    expect($second->id)->not->toBe($first->id)
        ->and(WebsitePhoto::query()->whereKey($first->id)->exists())->toBeFalse()
        ->and(StoredFile::query()->whereKey($first->file_id)->exists())->toBeTrue();
    $disk->assertMissing(Website::copies($first));
    $disk->assertExists(Website::copies($second));

    // The name cleared: the photo is withdrawn but kept for the person; named again, it is published again.
    app(SavePerson::class)->handle($person, $group, personInput(['name' => '']));
    expect($person->refresh()->name)->toBeNull()
        ->and($person->photo_id)->toBe($second->id)
        ->and($second->refresh()->public)->toBeFalse();
    $disk->assertMissing(Website::copies($second));
    app(SavePerson::class)->handle($person, $group, personInput(['name' => 'Karma Dorji']));
    $disk->assertExists(Website::copies($second));

    // Removed: withdrawn and its row deleted.
    app(SavePerson::class)->handle($person, $group, personInput(['remove_photo' => true]));
    expect($person->refresh()->photo_id)->toBeNull()
        ->and(WebsitePhoto::query()->whereKey($second->id)->exists())->toBeFalse();
    $disk->assertMissing(Website::copies($second));

    // Deleted: the person's photo goes with them; the original stays.
    app(SavePerson::class)->handle($person, $group, personInput(['photo' => Website::jpeg('third.jpg')]));
    $third = WebsitePhoto::query()->findOrFail($person->refresh()->photo_id);
    $disk->assertExists(Website::copies($third));
    app(DeletePerson::class)->handle($person);
    expect(WebsitePerson::query()->whereKey($person->id)->exists())->toBeFalse()
        ->and(WebsitePhoto::query()->whereKey($third->id)->exists())->toBeFalse()
        ->and(StoredFile::query()->whereKey($third->file_id)->exists())->toBeTrue()
        ->and($disk->allFiles())->toBe([])
        ->and(AuditEvent::query()->where('subject_id', $person->id)->orderByDesc('created_at')->orderByDesc('id')->value('action'))->toBe('website.person.deleted');

    // A nameless person's photo is stored with the role as its description, and never copied.
    $nameless = app(SavePerson::class)->handle(null, $group, personInput(['name' => null, 'role' => 'Head of Early Years', 'photo' => Website::jpeg('nameless.jpg')]));
    expect(WebsitePhoto::query()->findOrFail($nameless->photo_id)->alt)->toBe('Head of Early Years')
        ->and($disk->allFiles())->toBe([]);
});

it('refuses to delete a photo a person shows (W4 carry), and refuses a file that is not an image on the photo', function (): void {
    peopleEditor();
    $group = app(SavePeopleGroup::class)->handle(null, 'Board members');
    $person = app(SavePerson::class)->handle(null, $group, personInput(['photo' => Website::jpeg()]));
    $photo = WebsitePhoto::query()->findOrFail($person->photo_id);

    $refused = peopleRefusal(fn () => app(DeletePhoto::class)->handle($photo));
    expect([$refused->field, $refused->messageKey])->toBe(['photo', 'website.photos.in_use'])
        ->and(WebsitePhoto::query()->whereKey($photo->id)->exists())->toBeTrue()
        ->and($photo->refresh()->public_at)->not->toBeNull();
    Website::publicDisk()->assertExists(Website::copies($photo));

    // The store's refusal shows on the person's photo field, and nothing changes.
    $refused = peopleRefusal(fn () => app(SavePerson::class)->handle($person, $group, personInput(['name' => 'Changed', 'photo' => UploadedFile::fake()->createWithContent('notes.jpg', 'not an image')])));
    expect([$refused->field, $refused->messageKey])->toBe(['photo', 'files.not_an_image'])
        ->and($person->refresh()->name)->toBe('Karma Dorji')
        ->and($person->photo_id)->toBe($photo->id);
});

it('locks the group, then the person, then the photo', function (): void {
    peopleEditor();
    $group = app(SavePeopleGroup::class)->handle(null, 'Board members');
    $person = app(SavePerson::class)->handle(null, $group, personInput(['photo' => Website::jpeg()]));

    $saved = LockOrder::record(fn () => app(SavePerson::class)->handle($person, $group, personInput(['name' => 'Pema Lhamo'])));
    $deleted = LockOrder::record(fn () => app(DeletePerson::class)->handle($person->refresh()));

    expect(array_slice($saved, 0, 3))->toBe(['website_people_groups update', 'website_people update', 'website_photos update'])
        ->and(array_slice($deleted, 0, 3))->toBe(['website_people_groups update', 'website_people update', 'website_photos update']);
});

it('keeps people to the school that wrote them, and counts them as website content', function (): void {
    peopleEditor();
    $content = fn (): bool => app(WebsiteContent::class)->isEmpty();
    expect($content())->toBeTrue();
    $group = app(SavePeopleGroup::class)->handle(null, 'Board members');
    expect($content())->toBeTrue();
    app(SavePerson::class)->handle(null, $group, personInput(['name' => null]));
    expect($content())->toBeFalse();

    $other = Website::school('riverside.test');
    app(CurrentSchool::class)->run($other, function () use ($content, $group): void {
        expect($content())->toBeTrue()
            ->and(WebsitePeopleGroup::query()->whereKey($group->id)->exists())->toBeFalse()
            ->and(app(PublicSite::class)->peopleGroups())->toBeEmpty();
    });
});

it('lets an editor add groups and people, edit, move and delete them on the People screen', function (): void {
    $school = peopleEditor();

    Livewire::test(People::class)->set('groupName', 'Board members')->call('addGroup')->assertHasNoErrors();
    Livewire::test(People::class)->set('groupName', '')->call('addGroup')->assertHasErrors(['groupName']);
    Livewire::test(People::class)->set('groupName', 'Facilitators')->call('addGroup');
    [$board, $facilitators] = WebsitePeopleGroup::query()->orderBy('position')->get()->all();

    // Renamed and moved.
    Livewire::test(People::class)->set("groupNames.{$facilitators->id}", 'Our facilitators')->call('renameGroup', $facilitators->id)->assertHasNoErrors();
    Livewire::test(People::class)->call('moveGroup', $facilitators->id, 'up');
    expect(groupOrder())->toBe(['Our facilitators', 'Board members']);

    // A person added with a photo, then a nameless one: the screen says the nameless one is hidden.
    Livewire::test(People::class)->call('newPerson', $board->id)
        ->set('personName', 'Karma Dorji')->set('personRole', 'Chairperson')->set('personPhoto', Website::jpeg('chair.jpg'))
        ->call('savePerson')->assertHasNoErrors();
    Livewire::test(People::class)->call('newPerson', $board->id)->set('personRole', '')->call('savePerson')->assertHasErrors(['personRole']);
    $screen = Livewire::test(People::class)->call('newPerson', $board->id)->set('personRole', 'Board Member');
    $screen->call('savePerson');
    $screen->assertHasNoErrors();
    $screen->assertSee(__('website.people.hidden'));
    [$chair, $member] = WebsitePerson::query()->orderBy('position')->get()->all();
    expect($chair->photo_id)->not->toBeNull();
    Website::publicDisk()->assertExists(Website::copies(WebsitePhoto::query()->findOrFail($chair->photo_id)));

    // Edited (named, moved to the other group), moved within it, and deleted once confirmed.
    Livewire::test(People::class)->call('editPerson', $member->id)->assertSet('personRole', 'Board Member')
        ->set('personName', 'Pema Lhamo')->set('personGroup', $facilitators->id)->call('savePerson')->assertHasNoErrors();
    expect($member->refresh()->name)->toBe('Pema Lhamo')->and($member->group_id)->toBe($facilitators->id);
    Livewire::test(People::class)->call('editPerson', $chair->id)->set('personGroup', $facilitators->id)->call('savePerson');
    Livewire::test(People::class)->call('movePerson', $chair->id, 'up');
    expect(peopleOrder($facilitators))->toBe(['Karma Dorji', 'Pema Lhamo']);

    Livewire::test(People::class)->call('askDeletePerson', $chair->id)->assertSee(__('website.people.delete_confirm', ['name' => 'Karma Dorji']))->call('deletePerson');
    expect(WebsitePerson::query()->whereKey($chair->id)->exists())->toBeFalse()
        ->and(Website::publicDisk()->allFiles())->toBe([]);

    // Another school's person is not found from this screen.
    $other = Website::school('riverside.test');
    $foreign = app(CurrentSchool::class)->run($other, fn (): WebsitePerson => WebsitePerson::factory()->create());
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Principal));
    Livewire::test(People::class)->call('editPerson', $foreign->id)->assertNotFound();

    // A facilitator may not open it.
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Facilitator));
    Livewire::test(People::class)->assertForbidden();
});

it('marks a person\'s photo whose public copies were never written and writes them on "Try again"', function (): void {
    peopleEditor();
    $group = app(SavePeopleGroup::class)->handle(null, 'Board members');
    // The queue worker is down: the save queues the write, and it never runs.
    Queue::fake();
    $person = app(SavePerson::class)->handle(null, $group, personInput(['photo' => Website::jpeg()]));
    $nameless = app(SavePerson::class)->handle(null, $group, personInput(['name' => null, 'photo' => Website::jpeg('n.jpg')]));
    $photo = WebsitePhoto::query()->findOrFail($person->photo_id);
    expect([$photo->public, $photo->public_at])->toBe([true, null]);

    // Only the named person's photo is marked: the nameless one's is not meant to be on the website.
    $screen = Livewire::test(People::class);
    $screen->assertSeeInOrder([__('website.photo_panel.not_on_site'), __('website.photo_panel.retry')]);
    expect(substr_count($screen->html(), __('website.photo_panel.not_on_site')))->toBe(1)
        ->and($screen->html())->toContain("retryPhoto('{$person->id}')")
        ->and($screen->html())->not->toContain("retryPhoto('{$nameless->id}')");

    $screen->call('retryPhoto', $person->id);
    $screen->assertHasNoErrors();
    $screen->assertSee(__('website.photo_panel.retried'));
    $jobs = Queue::pushed(WritePhotoRenditions::class, fn (WritePhotoRenditions $job): bool => $job->photoId === $photo->id);
    expect($jobs)->toHaveCount(2);
    $retry = $jobs->last();
    assert($retry instanceof WritePhotoRenditions);
    app()->call([$retry, 'handle']);

    Website::publicDisk()->assertExists(Website::copies($photo));
    Livewire::test(People::class)->assertDontSee(__('website.photo_panel.not_on_site'));
});

it('refuses an empty or repeated reorder in words before any row is locked, even for a group deleted meanwhile', function (): void {
    peopleEditor();
    $board = app(SavePeopleGroup::class)->handle(null, 'Board members');
    $chair = app(SavePerson::class)->handle(null, $board, personInput());
    $album = app(SaveAlbum::class)->handle(null, 'Campus');

    $locks = [];
    DB::listen(function (QueryExecuted $query) use (&$locks): void {
        if (str_contains(strtolower($query->sql), 'for update')) {
            $locks[] = $query->sql;
        }
    });
    foreach ([[], [$chair->id, $chair->id]] as $ids) {
        expect([peopleRefusal(fn () => app(ReorderPeople::class)->handle($board, $ids))->messageKey,
            peopleRefusal(fn () => app(ReorderPeopleGroups::class)->handle(array_map(fn (): string => $board->id, $ids)))->messageKey,
            peopleRefusal(fn () => app(ReorderAlbums::class)->handle(array_map(fn (): string => $album->id, $ids)))->messageKey,
        ])->toBe(['website.people.reorder_mismatch', 'website.people.groups_reorder_mismatch', 'website.album.reorder_mismatch']);
    }
    expect($locks)->toBe([]);

    // A group deleted meanwhile: an empty or repeated list is still the mismatch in words, not a not-found.
    $gone = new WebsitePeopleGroup;
    $gone->forceFill(['id' => (string) Str::uuid7()]);
    foreach ([[], [$chair->id, $chair->id]] as $ids) {
        expect(peopleRefusal(fn () => app(ReorderPeople::class)->handle($gone, $ids))->messageKey)->toBe('website.people.reorder_mismatch');
    }
});

it('deletes an empty group, audited, and the other groups keep their order; a new group goes last and moves still work', function (): void {
    peopleEditor();
    [$board, $management, $facilitators] = array_map(fn (string $name): WebsitePeopleGroup => app(SavePeopleGroup::class)->handle(null, $name), ['Board members', 'Management team', 'Facilitators']);
    app(SavePerson::class)->handle(null, $board, personInput());

    app(DeletePeopleGroup::class)->handle($management);

    expect(WebsitePeopleGroup::query()->whereKey($management->id)->exists())->toBeFalse()
        ->and(groupOrder())->toBe(['Board members', 'Facilitators'])
        ->and(AuditEvent::query()->where('subject_id', $management->id)->orderByDesc('created_at')->orderByDesc('id')->value('action'))->toBe('website.people_group.deleted');

    // The positions keep their gap, as an album's or a person's delete leaves one: the order is what counts.
    expect(WebsitePeopleGroup::query()->orderBy('position')->pluck('position')->all())->toBe([1, 3]);
    app(SavePeopleGroup::class)->handle(null, 'Advisers');
    expect(groupOrder())->toBe(['Board members', 'Facilitators', 'Advisers']);
    Livewire::test(People::class)->call('moveGroup', $facilitators->id, 'up');
    expect(groupOrder())->toBe(['Facilitators', 'Board members', 'Advisers'])
        ->and(WebsitePeopleGroup::query()->orderBy('position')->pluck('position')->all())->toBe([1, 2, 3]);
});

it('refuses to delete a group that still has people, a nameless one too, and keeps it', function (): void {
    peopleEditor();
    $board = app(SavePeopleGroup::class)->handle(null, 'Board members');
    $advisers = app(SavePeopleGroup::class)->handle(null, 'Advisers');
    app(SavePerson::class)->handle(null, $board, personInput());
    app(SavePerson::class)->handle(null, $advisers, personInput(['name' => null, 'role' => 'Adviser']));

    foreach ([$board, $advisers] as $group) {
        $refusal = peopleRefusal(fn () => app(DeletePeopleGroup::class)->handle($group));
        expect([$refusal->field, $refusal->messageKey, $refusal->message()])->toBe(['group', 'website.people.group_not_empty', 'Move or delete the people in this group first.']);
    }
    expect(groupOrder())->toBe(['Board members', 'Advisers'])
        ->and(WebsitePerson::query()->count())->toBe(2);
});

it('locks the group before it looks for its people', function (): void {
    peopleEditor();
    $group = app(SavePeopleGroup::class)->handle(null, 'Board members');

    $locks = LockOrder::record(fn () => app(DeletePeopleGroup::class)->handle($group));

    expect($locks[0] ?? null)->toBe('website_people_groups update');
});

it('refuses a group delete to a role without website.manage, and never finds another school\'s group', function (): void {
    $school = peopleEditor();
    $board = app(SavePeopleGroup::class)->handle(null, 'Board members');

    $other = Website::school('riverside.test');
    $foreign = app(CurrentSchool::class)->run($other, fn (): WebsitePeopleGroup => WebsitePeopleGroup::factory()->create(['name' => 'Their board']));
    expect(fn () => app(DeletePeopleGroup::class)->handle($foreign))->toThrow(ModelNotFoundException::class);
    Livewire::test(People::class)->call('askDeleteGroup', $foreign->id)->assertNotFound();
    expect(app(CurrentSchool::class)->run($other, fn (): bool => WebsitePeopleGroup::query()->whereKey($foreign->id)->exists()))->toBeTrue();

    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Facilitator));
    expect(fn () => app(DeletePeopleGroup::class)->handle($board))->toThrow(AuthorizationException::class);
    expect(app(CurrentSchool::class)->run($school, fn (): bool => WebsitePeopleGroup::query()->whereKey($board->id)->exists()))->toBeTrue();
});

it('deletes an empty group on the People screen once confirmed, and says why a group with people is kept', function (): void {
    peopleEditor();
    $board = app(SavePeopleGroup::class)->handle(null, 'Board members');
    $advisers = app(SavePeopleGroup::class)->handle(null, 'Advisers');
    app(SavePerson::class)->handle(null, $board, personInput());

    $screen = Livewire::test(People::class)->assertSee("askDeleteGroup('{$advisers->id}')", false);
    $screen->call('askDeleteGroup', $advisers->id)->assertSee(__('website.people.delete_group_confirm', ['name' => 'Advisers']));
    $screen->call('cancelDeleteGroup')->assertDontSee(__('website.people.delete_group_confirm', ['name' => 'Advisers']));
    expect(groupOrder())->toBe(['Board members', 'Advisers']);

    // The person form open to add someone to the group closes with it.
    $screen->call('newPerson', $advisers->id)->assertSet('personOpen', true);
    $screen->call('askDeleteGroup', $advisers->id)->call('deleteGroup');
    $screen->assertHasNoErrors();
    $screen->assertSet('personOpen', false)
        ->assertSee(__('website.people.group_deleted', ['name' => 'Advisers']))
        ->assertSet('groupNames', [$board->id => 'Board members']);
    expect(groupOrder())->toBe(['Board members']);

    Livewire::test(People::class)->call('askDeleteGroup', $board->id)->call('deleteGroup')
        ->assertHasErrors(['listError' => 'Move or delete the people in this group first.']);
    expect(groupOrder())->toBe(['Board members']);
});

it('offers Delete group only for a group with no one in it; the action still refuses one with people', function (): void {
    peopleEditor();
    $board = app(SavePeopleGroup::class)->handle(null, 'Board members');
    $advisers = app(SavePeopleGroup::class)->handle(null, 'Advisers');
    app(SavePerson::class)->handle(null, $board, personInput());

    Livewire::test(People::class)
        ->assertSee("askDeleteGroup('{$advisers->id}')", false)
        ->assertDontSee("askDeleteGroup('{$board->id}')", false)
        ->assertSee(__('website.people.delete_group_label', ['name' => 'Advisers']))
        ->assertDontSee(__('website.people.delete_group_label', ['name' => 'Board members']));
});

it('does nothing when Confirm is pressed with no group or person asked about (a double click)', function (): void {
    peopleEditor();
    $board = app(SavePeopleGroup::class)->handle(null, 'Board members');
    app(SavePerson::class)->handle(null, $board, personInput());

    $screen = Livewire::test(People::class);
    $screen->call('deleteGroup')->assertHasNoErrors();
    $screen->call('deletePerson')->assertHasNoErrors();
    $screen->assertOk();

    // A second Confirm after the first did its work.
    $advisers = app(SavePeopleGroup::class)->handle(null, 'Advisers');
    $screen = Livewire::test(People::class)->call('askDeleteGroup', $advisers->id)->call('deleteGroup');
    $screen->call('deleteGroup')->assertHasNoErrors();
    $screen->assertOk();

    expect(groupOrder())->toBe(['Board members'])
        ->and(peopleOrder($board))->toBe(['Karma Dorji']);
});
