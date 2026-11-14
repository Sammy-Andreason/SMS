<?php

declare(strict_types=1);

use App\Modules\People\Models\Staff;
use App\Modules\School\AcademicYearStatus;
use App\Modules\School\Actions\ReopenYear;
use App\Modules\School\Actions\SaveSection;
use App\Modules\School\Actions\SyncClassSubjects;
use App\Modules\School\Actions\VoidSection;
use App\Modules\School\Livewire\AcademicYears\Form as YearForm;
use App\Modules\School\Livewire\AcademicYears\Index as YearIndex;
use App\Modules\School\Livewire\Classes\Form as ClassForm;
use App\Modules\School\Livewire\Classes\Index as ClassIndex;
use App\Modules\School\Livewire\Sections\Form as SectionForm;
use App\Modules\School\Livewire\Sections\Index as SectionIndex;
use App\Modules\School\Livewire\Subjects\ClassSubjects;
use App\Modules\School\Livewire\Subjects\Index as SubjectIndex;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\ClassSubject;
use App\Modules\School\Models\SchoolClass;
use App\Modules\School\Models\Section;
use App\Modules\School\Models\Subject;
use App\Modules\School\SectionStatus;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\User;
use App\Platform\Tenancy\Models\School;
use App\Platform\Ui\Table\TableView;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\DB;
use Livewire\Component;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;

afterEach(function (): void {
    ActsInSchool::none();
});

/**
 * The ids of the rows a kit screen shows on its current page.
 *
 * @param  Testable<covariant Component>  $component
 * @return list<string>
 */
function setupRowIds(Testable $component): array
{
    $table = $component->viewData('table');
    if (! $table instanceof TableView) {
        throw new LogicException('The component did not render a table.');
    }

    return array_map(fn ($row): string => is_string($key = $row->getKey()) ? $key : '', $table->rows);
}

/**
 * A picker's options (value => label) as the component's view received them.
 *
 * @param  Testable<covariant Component>  $component
 * @return array<string, string>
 */
function setupOptions(Testable $component, string $name): array
{
    $options = $component->viewData($name);
    if (! is_array($options)) {
        throw new LogicException("No [{$name}] options.");
    }

    $typed = [];
    foreach ($options as $value => $label) {
        $typed[(string) $value] = is_string($label) ? $label : '';
    }

    return $typed;
}

it('creates an academic year and makes it current', function (): void {
    [$a] = twoSchools();
    ActsInSchool::setupAdmin($a);

    Livewire::test(YearForm::class)
        ->set('name', '2027')
        ->set('startsOn', '2027-02-01')
        ->set('endsOn', '2027-12-15')
        ->call('save')
        ->assertRedirect(route('school.setup.years', ['school' => $a]));

    $year = AcademicYear::query()->where('name', '2027')->firstOrFail();
    expect($year->status)->toBe(AcademicYearStatus::Upcoming)
        ->and($year->starts_on->toDateString())->toBe('2027-02-01');

    // "Make current" asks first: nothing changes until it is confirmed.
    $index = Livewire::test(YearIndex::class)
        ->assertSee(__('school.setup.years.make_current'))
        ->call('askRowAction', 'make_current', $year->id)
        ->assertSee(__('school.setup.years.make_current_confirm'));
    expect($year->fresh()?->status)->toBe(AcademicYearStatus::Upcoming);

    $index->call('confirmRowAction')->assertHasNoErrors();
    expect($year->fresh()?->status)->toBe(AcademicYearStatus::Current);
});

it('adds a class and a section in the current year with a class facilitator', function (): void {
    [$a] = twoSchools();
    ActsInSchool::setupAdmin($a);
    $year = AcademicYear::factory()->current()->create(['name' => '2026']);
    $karma = Staff::factory()->create(['name' => 'Karma Wangchuk']);

    Livewire::test(ClassForm::class)
        ->set('name', 'V')
        ->set('position', '7')
        ->call('save')
        ->assertRedirect(route('school.setup.classes', ['school' => $a]));
    $class = SchoolClass::query()->where('name', 'V')->firstOrFail();
    expect($class->position)->toBe(7);

    // The new-section form starts in the current year.
    $form = Livewire::test(SectionForm::class)->assertSet('year', $year->id);
    expect(setupOptions($form, 'facilitators'))->toHaveKey($karma->id);

    $form->set('schoolClass', $class->id)
        ->set('name', 'A')
        ->set('facilitator', $karma->id)
        ->call('save')
        ->assertRedirect(route('school.setup.sections', ['school' => $a, 'year' => $year->id]));

    $section = Section::query()->where('class_id', $class->id)->firstOrFail();
    expect($section->academic_year_id)->toBe($year->id)
        ->and($section->name)->toBe('A')
        ->and($section->class_facilitator_staff_id)->toBe($karma->id);

    // The list shows the class, the section and the facilitator's name.
    Livewire::test(SectionIndex::class)->assertSee('Karma Wangchuk')->assertSee('V');
});

it('assigns subjects to a class', function (): void {
    [$a] = twoSchools();
    ActsInSchool::setupAdmin($a);
    $class = SchoolClass::factory()->create(['name' => 'III']);
    $english = Subject::factory()->create(['name' => 'English']);
    $maths = Subject::factory()->create(['name' => 'Mathematics']);
    Subject::factory()->create(['name' => 'Dzongkha']);

    Livewire::test(ClassSubjects::class, ['class' => $class])
        ->set('subjects', [$english->id, $maths->id])
        ->call('save')
        ->assertRedirect(route('school.setup.classes', ['school' => $a]));

    expect(ClassSubject::query()->where('class_id', $class->id)->pluck('subject_id')->sort()->values()->all())
        ->toBe(collect([$english->id, $maths->id])->sort()->values()->all());

    // Opening it again shows what is assigned.
    Livewire::test(ClassSubjects::class, ['class' => $class])->assertSet('subjects', fn (array $ids): bool => count($ids) === 2);
});

it('archives a subject and hides it from pickers', function (): void {
    [$a] = twoSchools();
    ActsInSchool::setupAdmin($a);
    $class = SchoolClass::factory()->create();
    $art = Subject::factory()->create(['name' => 'Arts']);
    $music = Subject::factory()->create(['name' => 'Music']);
    // Already taught to the class when it is archived: kept on the class, not silently dropped by the next save.
    ClassSubject::factory()->create(['class_id' => $class->id, 'subject_id' => $music->id]);

    expect(setupOptions(Livewire::test(ClassSubjects::class, ['class' => $class]), 'options'))->toHaveKeys([$art->id, $music->id]);

    Livewire::test(SubjectIndex::class)
        ->call('askRowAction', 'archive', $art->id)
        ->assertSee(__('school.setup.subjects.archive_confirm'))
        ->call('confirmRowAction');
    Livewire::test(SubjectIndex::class)->call('runRowAction', 'archive', $music->id);

    expect($art->fresh()?->archived_at)->not->toBeNull()
        ->and($music->fresh()?->archived_at)->not->toBeNull();

    $picker = Livewire::test(ClassSubjects::class, ['class' => $class]);
    expect(setupOptions($picker, 'options'))->not->toHaveKey($art->id);
    expect(setupOptions($picker, 'options'))->not->toHaveKey($music->id);

    $picker->set('subjects', [])->call('save')->assertHasNoErrors();
    expect(ClassSubject::query()->where('class_id', $class->id)->pluck('subject_id')->all())->toBe([$music->id]);

    // The list still shows it, marked archived, with no second archive.
    $list = Livewire::test(SubjectIndex::class)->set('search', 'Arts')->assertSee(__('school.setup.status.archived'));
    expect($list->html())->not->toContain("askRowAction('archive'");
});

it('forbids a facilitator from the setup forms but lets them view the lists', function (): void {
    [$a] = twoSchools();
    $facilitator = ActsInSchool::userWithRole($a, Role::Facilitator);
    [$year, $class, $section, $subject] = inSchool($a, fn (): array => [
        AcademicYear::factory()->create(), SchoolClass::factory()->create(), Section::factory()->create(), Subject::factory()->create(),
    ]);
    http()->actingAs($facilitator, 'web');
    $base = "/s/{$a->slug}/setup";

    foreach (['years', 'classes', 'sections', 'subjects'] as $list) {
        http()->get("{$base}/{$list}")->assertOk()->assertDontSee(__("school.setup.{$list}.add"));
    }

    foreach ([
        "{$base}/years/create", "{$base}/years/{$year->id}/edit",
        "{$base}/classes/create", "{$base}/classes/{$class->id}/edit", "{$base}/classes/{$class->id}/subjects",
        "{$base}/sections/create", "{$base}/sections/{$section->id}/edit",
        "{$base}/subjects/create", "{$base}/subjects/{$subject->id}/edit",
    ] as $form) {
        http()->get($form)->assertForbidden();
    }

    // The components refuse too, not only their routes, and the lists offer no row actions.
    ActsInSchool::signedIn($a, $facilitator);
    Livewire::test(YearForm::class)->assertForbidden();
    Livewire::test(ClassIndex::class)->call('runRowAction', 'archive', $class->id)->assertForbidden();
    Livewire::test(SectionIndex::class)->assertDontSee(__('school.setup.sections.void'));
    expect($class->fresh()?->archived_at)->toBeNull();
});

it('refuses Archive on a subject, Void on a section and Make current to a facilitator, and changes nothing', function (): void {
    [$a] = twoSchools();
    $facilitator = ActsInSchool::userWithRole($a, Role::Facilitator);
    ActsInSchool::signedIn($a, $facilitator);
    $upcoming = AcademicYear::factory()->create(['name' => '2027', 'starts_on' => '2027-03-01', 'ends_on' => '2027-12-15']);
    $current = AcademicYear::factory()->current()->create(['name' => '2026', 'starts_on' => '2026-03-01', 'ends_on' => '2026-12-15']);
    $section = Section::factory()->create(['academic_year_id' => $current->id]);
    $subject = Subject::factory()->create();

    // Each row is one the action applies to, so the refusal is the permission's.
    Livewire::test(SubjectIndex::class)->call('runRowAction', 'archive', $subject->id)->assertForbidden();
    Livewire::test(SubjectIndex::class)->call('askRowAction', 'archive', $subject->id)->assertForbidden();
    Livewire::test(SectionIndex::class)->call('runRowAction', 'void', $section->id, 'made by mistake')->assertForbidden();
    Livewire::test(YearIndex::class)->call('runRowAction', 'make_current', $upcoming->id)->assertForbidden();

    expect($subject->fresh()?->archived_at)->toBeNull()
        ->and($section->fresh()?->status)->toBe(SectionStatus::Active)
        ->and($upcoming->fresh()?->status)->toBe(AcademicYearStatus::Upcoming);
});

it('offers only this school\'s staff in the class facilitator select', function (): void {
    [$a, $b] = twoSchools();
    $theirs = inSchool($b, fn (): Staff => Staff::factory()->create(['name' => 'Other School Person']));
    ActsInSchool::setupAdmin($a);
    $year = AcademicYear::factory()->current()->create();
    $class = SchoolClass::factory()->create();
    $ours = Staff::factory()->create(['name' => 'Pema Choden']);
    $gone = Staff::factory()->create(['name' => 'Archived Person', 'archived_at' => '2026-01-01 00:00:00']);

    $form = Livewire::test(SectionForm::class);
    $facilitators = setupOptions($form, 'facilitators');
    expect($facilitators)->toHaveKey($ours->id);
    expect($facilitators)->not->toHaveKey($theirs->id);
    expect($facilitators)->not->toHaveKey($gone->id);
    $form->assertDontSee('Other School Person')->assertDontSee('Archived Person');

    // Another school's staff id sent anyway is refused under the field, and nothing is saved.
    $form->set('year', $year->id)->set('schoolClass', $class->id)->set('name', 'A')->set('facilitator', $theirs->id)
        ->call('save')
        ->assertSee(__('school.section.facilitator_invalid'));
    $form->assertHasErrors(['facilitator']);
    expect(Section::query()->count())->toBe(0);
});

it('answers 404 for another school\'s year id in the edit URL', function (): void {
    [$a, $b] = twoSchools();
    $admin = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    $ours = inSchool($a, fn (): AcademicYear => AcademicYear::factory()->create(['name' => 'Our year']));
    $theirs = inSchool($b, fn (): AcademicYear => AcademicYear::factory()->create(['name' => 'Their year']));
    http()->actingAs($admin, 'web');

    http()->get("/s/{$a->slug}/setup/years/{$ours->id}/edit")->assertOk()->assertSee('Our year');
    http()->get("/s/{$a->slug}/setup/years/{$theirs->id}/edit")->assertNotFound()->assertDontSee('Their year');
});

it('saves through the Action, so an audit event is written', function (): void {
    [$a] = twoSchools();
    $user = ActsInSchool::setupAdmin($a);

    Livewire::test(ClassForm::class)->set('name', 'PP')->set('position', '1')->call('save')->assertHasNoErrors();
    $class = SchoolClass::query()->where('name', 'PP')->firstOrFail();

    Livewire::test(ClassForm::class, ['class' => $class])->assertSet('name', 'PP')->set('name', 'Pre-primary')->call('save');

    expect(dbRows('select action, actor_user_id from audit_events where subject_id = ? order by occurred_at, action', [$class->id]))->toBe([
        ['action' => 'school.class.created', 'actor_user_id' => $user->id],
        ['action' => 'school.class.updated', 'actor_user_id' => $user->id],
    ]);
});

// --- Controller rulings ---------------------------------------------------------------------------------------

it('offers Reopen only on the year ReopenYear would accept, to the school admin, after confirming', function (): void {
    [$a] = twoSchools();
    ActsInSchool::setupAdmin($a);
    $older = AcademicYear::factory()->closed()->create(['name' => '2024', 'starts_on' => '2024-03-01', 'ends_on' => '2024-12-15']);
    $latest = AcademicYear::factory()->closed()->create(['name' => '2025', 'starts_on' => '2025-03-01', 'ends_on' => '2025-12-15']);
    $current = AcademicYear::factory()->current()->create(['name' => '2026', 'starts_on' => '2026-03-01', 'ends_on' => '2026-12-15']);

    $index = Livewire::test(YearIndex::class);
    $html = $index->html();
    // One Reopen button (the latest closed year's) and no Make current (no upcoming year).
    expect(substr_count($html, "askRowAction('reopen'"))->toBe(1)
        ->and($html)->toContain("askRowAction('reopen', '{$latest->id}')")
        ->and($html)->not->toContain("askRowAction('make_current'");

    Livewire::test(YearIndex::class)->call('runRowAction', 'reopen', $older->id)->assertForbidden();
    Livewire::test(YearIndex::class)->call('runRowAction', 'make_current', $current->id)->assertForbidden();

    $index->call('askRowAction', 'reopen', $latest->id)->assertSee(__('school.setup.years.reopen_confirm'));
    expect($latest->fresh()?->status)->toBe(AcademicYearStatus::Closed);
    $index->call('confirmRowAction');

    expect($latest->fresh()?->status)->toBe(AcademicYearStatus::Current)
        ->and($current->fresh()?->status)->toBe(AcademicYearStatus::Upcoming)
        ->and($older->fresh()?->status)->toBe(AcademicYearStatus::Closed);

    // The page the confirm request answered with: Reopen now sits on the older closed year only. (The reopened
    // year, now current, must not keep the button it had before the action ran.)
    $after = $index->html();
    expect(substr_count($after, "askRowAction('reopen'"))->toBe(1)
        ->and($after)->toContain("askRowAction('reopen', '{$older->id}')")
        ->and($after)->not->toContain("askRowAction('reopen', '{$latest->id}')");
});

it('asks ReopenYear which year it would reopen', function (): void {
    [$a] = twoSchools();
    ActsInSchool::as($a);
    expect(ReopenYear::reopenableId())->toBeNull();

    AcademicYear::factory()->closed()->create(['starts_on' => '2024-03-01', 'ends_on' => '2024-12-15']);
    $latest = AcademicYear::factory()->closed()->create(['starts_on' => '2025-03-01', 'ends_on' => '2025-12-15']);
    AcademicYear::factory()->current()->create(['starts_on' => '2026-03-01', 'ends_on' => '2026-12-15']);

    expect(ReopenYear::reopenableId())->toBe($latest->id);
});

it('does not offer Reopen to a role without school.year.reopen', function (): void {
    [$a] = twoSchools();
    $principal = ActsInSchool::userWithRole($a, Role::Principal);
    ActsInSchool::signedIn($a, $principal);
    $closed = AcademicYear::factory()->closed()->create();

    Livewire::test(YearIndex::class)->assertDontSee(__('school.setup.years.reopen'))
        ->call('runRowAction', 'reopen', $closed->id)->assertForbidden();
    expect($closed->fresh()?->status)->toBe(AcademicYearStatus::Closed);
});

it('offers Make current but not Reopen to support, which manages years but may not reopen one (O11)', function (): void {
    [$a] = twoSchools();
    $user = ActsInSchool::userWithRole($a, Role::Principal);
    ActsInSchool::signedIn($a, $user);
    // No school record grants Support (a Task 15 grant does): bind the access it would resolve to.
    app()->instance(AccessContext::class, new AccessContext($user->id, [Role::Support], null, [], null, app(PermissionRegistry::class)));
    $closed = AcademicYear::factory()->closed()->create(['starts_on' => '2025-03-01', 'ends_on' => '2025-12-15']);
    $upcoming = AcademicYear::factory()->create(['starts_on' => '2027-03-01', 'ends_on' => '2027-12-15']);

    $html = Livewire::test(YearIndex::class)->html();
    expect($html)->toContain("askRowAction('make_current', '{$upcoming->id}')")
        ->and($html)->not->toContain("askRowAction('reopen'");

    Livewire::test(YearIndex::class)->call('runRowAction', 'reopen', $closed->id)->assertForbidden();
    expect($closed->fresh()?->status)->toBe(AcademicYearStatus::Closed);
});

it('voids a section with a reason that reaches the audit event, and hides it from the list and pickers', function (): void {
    [$a] = twoSchools();
    ActsInSchool::setupAdmin($a);
    $year = AcademicYear::factory()->current()->create();
    $class = SchoolClass::factory()->create(['name' => 'IV']);
    $mistake = Section::factory()->create(['academic_year_id' => $year->id, 'class_id' => $class->id, 'name' => 'Z']);
    $kept = Section::factory()->create(['academic_year_id' => $year->id, 'class_id' => $class->id, 'name' => 'A']);

    $index = Livewire::test(SectionIndex::class)->call('askRowAction', 'void', $mistake->id);
    // A reason is required.
    $index->set('reason', 'no')->call('confirmRowAction')->assertHasErrors(['reason']);
    expect($mistake->fresh()?->status)->toBe(SectionStatus::Active);

    $index->set('reason', 'Made by mistake')->call('confirmRowAction')->assertHasNoErrors();
    expect($mistake->fresh()?->status)->toBe(SectionStatus::Void)
        ->and(dbStrings('select reason from audit_events where subject_id = ? and action = ?', [$mistake->id, 'school.section.updated']))
        ->toBe(['Made by mistake']);

    expect(setupRowIds(Livewire::test(SectionIndex::class)))->toBe([$kept->id]);
});

it('refuses a section in a closed year or for an archived class, and leaves both out of the pickers', function (): void {
    [$a] = twoSchools();
    ActsInSchool::setupAdmin($a);
    $closed = AcademicYear::factory()->closed()->create(['starts_on' => '2025-03-01', 'ends_on' => '2025-12-15']);
    $open = AcademicYear::factory()->current()->create(['starts_on' => '2026-03-01', 'ends_on' => '2026-12-15']);
    $archived = SchoolClass::factory()->create(['name' => 'Old class', 'archived_at' => '2026-01-01 00:00:00']);
    $class = SchoolClass::factory()->create(['name' => 'VII']);

    // The Action refuses both, with a field error, before writing anything.
    expect(refusedWith(fn () => app(SaveSection::class)->handle(['academic_year_id' => $closed->id, 'class_id' => $class->id, 'name' => 'A'])))
        ->toBe('academic_year_id|school.section.year_closed')
        ->and(refusedWith(fn () => app(SaveSection::class)->handle(['academic_year_id' => $open->id, 'class_id' => $archived->id, 'name' => 'A'])))
        ->toBe('class_id|school.section.class_archived')
        ->and(Section::query()->count())->toBe(0);

    $form = Livewire::test(SectionForm::class);
    expect(setupOptions($form, 'years'))->toHaveKey($open->id)
        ->and(setupOptions($form, 'classes'))->toHaveKey($class->id);
    expect(setupOptions($form, 'years'))->not->toHaveKey($closed->id);
    expect(setupOptions($form, 'classes'))->not->toHaveKey($archived->id);

    // Sent anyway, the form shows the Action's refusal under its own field.
    $form->set('year', $closed->id)->set('schoolClass', $class->id)->set('name', 'A')->call('save')
        ->assertSee(__('school.section.year_closed'));
    $form->assertHasErrors(['year']);
    $form->set('year', $open->id)->set('schoolClass', $archived->id)->call('save')
        ->assertSee(__('school.section.class_archived'));
    $form->assertHasErrors(['schoolClass']);
    expect(Section::query()->count())->toBe(0);
});

it('falls back to the first page for a forged cursor on a date or a number sort column', function (): void {
    [$a] = twoSchools();
    ActsInSchool::setupAdmin($a);
    foreach (range(2000, 2029) as $y) {
        AcademicYear::factory()->create(['name' => (string) $y, 'starts_on' => "{$y}-03-01", 'ends_on' => "{$y}-12-15"]);
        SchoolClass::factory()->create(['name' => "Class {$y}", 'position' => $y - 2000]);
    }
    $uuid = '0198a000-0000-7000-8000-000000000000';
    $forged = fn (string $column, mixed $value): string => (new Cursor([$column => $value, 'id' => $uuid]))->encode();

    $years = Livewire::test(YearIndex::class)->call('sortBy', 'starts_on');
    $first = setupRowIds($years);
    expect($first)->toHaveCount(25);
    foreach (['not a date', '2026-13-45', ['a' => 1]] as $value) {
        $years->call('goToCursor', $forged('starts_on', $value))->assertOk();
        expect(setupRowIds($years))->toBe($first);
    }

    $classes = Livewire::test(ClassIndex::class)->call('sortBy', 'position');
    $first = setupRowIds($classes);
    foreach (['seven', '99999999999999999999', '1.5'] as $value) {
        $classes->call('goToCursor', $forged('position', $value))->assertOk();
        expect(setupRowIds($classes))->toBe($first);
    }

    // A real cursor on each still pages: 25, then the other 5, none twice.
    foreach ([[$years, 'starts_on'], [$classes, 'position']] as [$screen, $column]) {
        $screen->call('goToCursor', null);
        $page = setupRowIds($screen);
        $table = $screen->viewData('table');
        expect($table)->toBeInstanceOf(TableView::class);
        $screen->call('goToCursor', $table instanceof TableView ? $table->nextCursor : null);
        $next = setupRowIds($screen);
        expect($next)->toHaveCount(5)->and(array_intersect($page, $next))->toBe([]);
    }
});

it('falls back to the first page for a forged cursor in the URL of a full page load', function (): void {
    // Found in the browser pass: on a page GET, a cursor the kit had refused was read again from the request's
    // ?cursor= by Laravel's paginator, so the forged value still reached the query.
    [$a] = twoSchools();
    $admin = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    $year = inSchool($a, fn (): AcademicYear => AcademicYear::factory()->create(['name' => 'Shown year']));
    $forged = (new Cursor(['starts_on' => 'not a date', 'id' => '0198a000-0000-7000-8000-000000000000']))->encode();
    http()->actingAs($admin, 'web');

    http()->get("/s/{$a->slug}/setup/years?sort=starts_on&direction=desc&cursor={$forged}")->assertOk()->assertSee('Shown year');
    // A cursor for another sort is refused the same way, not applied as it stands.
    $otherSort = (new Cursor(['name' => 'Zzz', 'id' => $year->id]))->encode();
    http()->get("/s/{$a->slug}/setup/years?sort=starts_on&cursor={$otherSort}")->assertOk()->assertSee('Shown year');
});

it('falls back to the current year for a sections year that is junk or another school\'s', function (): void {
    [$a, $b] = twoSchools();
    $theirs = inSchool($b, fn (): AcademicYear => AcademicYear::factory()->create());
    ActsInSchool::setupAdmin($a);
    $current = AcademicYear::factory()->current()->create();
    $section = Section::factory()->create(['academic_year_id' => $current->id]);

    foreach (['', 'junk', $theirs->id, '0198a000-0000-7000-8000-000000000000'] as $year) {
        $index = Livewire::withQueryParams(['year' => $year])->test(SectionIndex::class)->assertOk();
        expect($index->get('year'))->toBe($current->id)
            ->and(setupRowIds($index))->toBe([$section->id]);
    }
});

it('archives a class after confirming and keeps it out of the section form', function (): void {
    [$a] = twoSchools();
    ActsInSchool::setupAdmin($a);
    $class = SchoolClass::factory()->create(['name' => 'Retired']);

    Livewire::test(ClassIndex::class)->call('askRowAction', 'archive', $class->id)
        ->assertSee(__('school.setup.classes.archive_confirm'))
        ->call('confirmRowAction');

    expect($class->fresh()?->archived_at)->not->toBeNull()
        ->and(dbStrings('select action from audit_events where subject_id = ?', [$class->id]))->toContain('school.class.archived')
        ->and(setupOptions(Livewire::test(SectionForm::class), 'classes'))->not->toHaveKey($class->id);
});

it('keeps an archived subject from being added, by the screen and by the Action, but keeps one already linked', function (): void {
    [$a] = twoSchools();
    ActsInSchool::setupAdmin($a);
    $class = SchoolClass::factory()->create();
    $english = Subject::factory()->create(['name' => 'English']);
    $linked = Subject::factory()->create(['name' => 'Old Music']);
    ClassSubject::factory()->create(['class_id' => $class->id, 'subject_id' => $linked->id]);
    $archived = Subject::factory()->create(['name' => 'Old Arts', 'archived_at' => '2026-01-01 00:00:00']);
    $linked->forceFill(['archived_at' => '2026-01-01 00:00:00'])->save();

    // The Action refuses a new link to an archived subject, and keeps an existing one.
    expect(refusedWith(fn () => app(SyncClassSubjects::class)->handle($class, [$english->id, $archived->id])))
        ->toBe('subjects|school.class.subject_archived')
        ->and(refusedWith(fn () => app(SyncClassSubjects::class)->handle($class, [$english->id, $linked->id])))->toBeNull();

    // The screen sends only what it offered: a forged archived id is dropped, the linked archived one is kept.
    Livewire::test(ClassSubjects::class, ['class' => $class])
        ->set('subjects', [$english->id, $archived->id])
        ->call('save')
        ->assertRedirect(route('school.setup.classes', ['school' => $a]));

    $ids = ClassSubject::query()->where('class_id', $class->id)->pluck('subject_id')->sort()->values()->all();
    expect($ids)->toBe(collect([$english->id, $linked->id])->sort()->values()->all());
});

it('refuses an archived staff member as a new class facilitator with the same error as an unknown id', function (): void {
    [$a] = twoSchools();
    ActsInSchool::setupAdmin($a);
    $year = AcademicYear::factory()->current()->create();
    $class = SchoolClass::factory()->create();
    $gone = Staff::factory()->create(['archived_at' => '2026-01-01 00:00:00']);
    $data = ['academic_year_id' => $year->id, 'class_id' => $class->id, 'name' => 'A'];

    $unknown = refusedWith(fn () => app(SaveSection::class)->handle([...$data, 'class_facilitator_staff_id' => '0198a000-0000-7000-8000-000000000000']));
    expect(refusedWith(fn () => app(SaveSection::class)->handle([...$data, 'class_facilitator_staff_id' => $gone->id])))
        ->toBe('class_facilitator_staff_id|school.section.facilitator_invalid')
        ->toBe($unknown)
        ->and(Section::query()->count())->toBe(0);

    // A section whose facilitator was archived later keeps them on an unchanged save.
    $active = Staff::factory()->create();
    $section = app(SaveSection::class)->handle([...$data, 'class_facilitator_staff_id' => $active->id]);
    $active->forceFill(['archived_at' => '2026-01-01 00:00:00'])->save();
    expect(refusedWith(fn () => app(SaveSection::class)->handle(['name' => 'A1', 'class_facilitator_staff_id' => $active->id], $section)))->toBeNull()
        ->and(refusedWith(fn () => app(SaveSection::class)->handle(['class_facilitator_staff_id' => $gone->id], $section)))
        ->toBe('class_facilitator_staff_id|school.section.facilitator_invalid');
});

it('decides "the facilitator it already has" on the stored row, not on the caller\'s model', function (): void {
    [$a] = twoSchools();
    ActsInSchool::setupAdmin($a);
    $year = AcademicYear::factory()->current()->create();
    $class = SchoolClass::factory()->create();
    $active = Staff::factory()->create();
    $gone = Staff::factory()->create(['archived_at' => '2026-01-01 00:00:00']);
    $section = app(SaveSection::class)->handle(['academic_year_id' => $year->id, 'class_id' => $class->id, 'name' => 'A', 'class_facilitator_staff_id' => $active->id]);

    // A caller's model with the archived id set but never saved (dirty), and a stale copy claiming it.
    $dirty = Section::query()->findOrFail($section->id);
    $dirty->class_facilitator_staff_id = $gone->id;
    $stale = Section::query()->findOrFail($section->id);
    $stale->setRawAttributes([...$stale->getAttributes(), 'class_facilitator_staff_id' => $gone->id], true);

    foreach ([$dirty, $stale] as $model) {
        expect(refusedWith(fn () => app(SaveSection::class)->handle(['class_facilitator_staff_id' => $gone->id], $model)))
            ->toBe('class_facilitator_staff_id|school.section.facilitator_invalid');
    }

    expect(Section::query()->whereKey($section->id)->value('class_facilitator_staff_id'))->toBe($active->id);
});

it('starts the sections list again at the first page when the year changes', function (): void {
    [$a] = twoSchools();
    ActsInSchool::setupAdmin($a);
    $class = SchoolClass::factory()->create();
    $current = AcademicYear::factory()->current()->create(['name' => '2026', 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31']);
    $next = AcademicYear::factory()->create(['name' => '2027', 'starts_on' => '2027-01-01', 'ends_on' => '2027-12-31']);
    foreach (range(1, 27) as $n) {
        Section::factory()->create(['academic_year_id' => $current->id, 'class_id' => $class->id, 'name' => sprintf('S%02d', $n)]);
    }
    $other = Section::factory()->create(['academic_year_id' => $next->id, 'class_id' => $class->id, 'name' => 'Next year']);

    $index = Livewire::test(SectionIndex::class);
    $table = $index->viewData('table');
    expect($table)->toBeInstanceOf(TableView::class);
    $index->call('goToCursor', $table instanceof TableView ? $table->nextCursor : null);
    expect($index->get('cursor'))->toBeString()->and(setupRowIds($index))->toHaveCount(2);

    $index->set('year', $next->id);
    expect($index->get('cursor'))->toBeNull()->and(setupRowIds($index))->toBe([$other->id]);
});

it('shows a class named like a translation key by its name in the sections class filter', function (): void {
    [$a] = twoSchools();
    ActsInSchool::setupAdmin($a);
    AcademicYear::factory()->current()->create();
    $class = SchoolClass::factory()->create(['name' => 'ui.form.save']);

    $html = Livewire::test(SectionIndex::class)->html();

    expect($html)->toContain('<option value="'.$class->id.'">ui.form.save</option>')
        ->and($html)->not->toContain('<option value="'.$class->id.'">'.__('ui.form.save').'</option>');
});

it('asks which year could be reopened only for someone who may reopen one', function (): void {
    [$a] = twoSchools();
    $facilitator = ActsInSchool::userWithRole($a, Role::Facilitator);
    $admin = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    inSchool($a, fn () => AcademicYear::factory()->closed()->create(['name' => '2025', 'starts_on' => '2025-03-01', 'ends_on' => '2025-12-15']));

    /** @return int how many times rendering the list asked for the reopenable year */
    $asked = function (User $user) use ($a): int {
        ActsInSchool::signedIn($a, $user);
        DB::flushQueryLog();
        DB::enableQueryLog();
        Livewire::test(YearIndex::class)->assertSee('2025');
        DB::disableQueryLog();
        ActsInSchool::none();

        return count(array_filter(DB::getQueryLog(), fn (array $query): bool => str_contains($query['query'], 'order by "ends_on" desc')));
    };

    expect($asked($facilitator))->toBe(0)
        ->and($asked($admin))->toBeGreaterThan(0);
});

// --- Owner decision O17: Restore --------------------------------------------------------------------------------

it('restores an archived class and an archived subject after confirming, audited, and back in the pickers', function (): void {
    [$a] = twoSchools();
    ActsInSchool::setupAdmin($a);
    AcademicYear::factory()->current()->create();
    $class = SchoolClass::factory()->create(['name' => 'Retired', 'archived_at' => '2026-01-01 00:00:00']);
    $subject = Subject::factory()->create(['name' => 'Latin', 'archived_at' => '2026-01-01 00:00:00']);
    $target = SchoolClass::factory()->create();

    $classes = Livewire::test(ClassIndex::class)->assertSee(__('school.setup.classes.restore'))
        ->call('askRowAction', 'restore', $class->id)
        ->assertSee(__('school.setup.classes.restore_confirm'));
    // Nothing changes until it is confirmed.
    expect($class->fresh()?->archived_at)->not->toBeNull();
    $classes->call('confirmRowAction')->assertHasNoErrors();

    Livewire::test(SubjectIndex::class)->call('askRowAction', 'restore', $subject->id)
        ->assertSee(__('school.setup.subjects.restore_confirm'))
        ->call('confirmRowAction')->assertHasNoErrors();

    expect($class->fresh()?->archived_at)->toBeNull()
        ->and($subject->fresh()?->archived_at)->toBeNull()
        ->and(dbStrings('select action from audit_events where subject_id = ?', [$class->id]))->toContain('school.class.restored')
        ->and(dbStrings('select action from audit_events where subject_id = ?', [$subject->id]))->toContain('school.subject.restored')
        ->and(setupOptions(Livewire::test(SectionForm::class), 'classes'))->toHaveKey($class->id)
        ->and(setupOptions(Livewire::test(ClassSubjects::class, ['class' => $target]), 'options'))->toHaveKey($subject->id);
});

it('offers Restore only on archived classes and subjects, refuses it on active ones and without the permission', function (): void {
    [$a] = twoSchools();
    $admin = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    $facilitator = ActsInSchool::userWithRole($a, Role::Facilitator);
    ActsInSchool::signedIn($a, $admin);
    $rows = [
        ClassIndex::class => [SchoolClass::factory()->create(), SchoolClass::factory()->create(['archived_at' => '2026-01-01 00:00:00'])],
        SubjectIndex::class => [Subject::factory()->create(), Subject::factory()->create(['archived_at' => '2026-01-01 00:00:00'])],
    ];

    foreach ($rows as $screen => [$active, $archived]) {
        ActsInSchool::signedIn($a, $admin);
        $html = Livewire::test($screen)->html();
        expect($html)->toContain("askRowAction('restore', '{$archived->id}')")
            ->and($html)->not->toContain("askRowAction('restore', '{$active->id}')")
            ->and($html)->toContain("askRowAction('archive', '{$active->id}')")
            ->and($html)->not->toContain("askRowAction('archive', '{$archived->id}')");
        Livewire::test($screen)->call('runRowAction', 'restore', $active->id)->assertForbidden();

        // A facilitator sees the list, is offered nothing, and is refused on a row Restore applies to.
        ActsInSchool::signedIn($a, $facilitator);
        Livewire::test($screen)->assertDontSee("askRowAction('restore'", false);
        Livewire::test($screen)->call('runRowAction', 'restore', $archived->id)->assertForbidden();
        Livewire::test($screen)->call('askRowAction', 'restore', $archived->id)->assertForbidden();

        expect($archived->fresh()?->archived_at)->not->toBeNull()
            ->and($active->fresh()?->archived_at)->toBeNull();
    }
});

// --- Owner decision O18: a closed year's sections are the school admin's alone ----------------------------------

/**
 * Binds the access a support grant would resolve to (Task 15; no school record gives it): it holds
 * school.class.manage, as the school admin does, but not school.section.edit_closed.
 */
function actAsSupport(School $school): void
{
    $user = ActsInSchool::userWithRole($school, Role::Principal);
    ActsInSchool::signedIn($school, $user);
    app()->instance(AccessContext::class, new AccessContext($user->id, [Role::Support], null, [], null, app(PermissionRegistry::class)));
}

it('lets only a school admin rename, re-assign or void a section of a closed year, at the Action', function (): void {
    [$a] = twoSchools();
    $admin = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    ActsInSchool::as($a);
    $closed = AcademicYear::factory()->closed()->create(['starts_on' => '2025-03-01', 'ends_on' => '2025-12-15']);
    $current = AcademicYear::factory()->current()->create(['starts_on' => '2026-03-01', 'ends_on' => '2026-12-15']);
    $staff = Staff::factory()->create();
    $old = Section::factory()->create(['academic_year_id' => $closed->id, 'name' => 'A']);
    $doomed = Section::factory()->create(['academic_year_id' => $closed->id, 'name' => 'B']);
    $live = Section::factory()->create(['academic_year_id' => $current->id, 'name' => 'A']);
    $refusal = 'section_id|school.section.closed_year';

    // Support manages classes and sections, but not a closed year's.
    actAsSupport($a);
    expect(refusedWith(fn () => app(SaveSection::class)->handle(['name' => 'Renamed'], $old->fresh())))->toBe($refusal)
        ->and(refusedWith(fn () => app(SaveSection::class)->handle(['class_facilitator_staff_id' => $staff->id], $old->fresh())))->toBe($refusal)
        ->and(refusedWith(fn () => app(VoidSection::class)->handle($doomed->fresh() ?? $doomed, 'not allowed')))->toBe($refusal)
        ->and($old->fresh()?->only(['name', 'class_facilitator_staff_id']))->toBe(['name' => 'A', 'class_facilitator_staff_id' => null])
        ->and($doomed->fresh()?->status)->toBe(SectionStatus::Active)
        // Positive control: the same access changes and voids a section of a year that is not closed.
        ->and(refusedWith(fn () => app(SaveSection::class)->handle(['name' => 'Live renamed'], $live->fresh())))->toBeNull();

    // With no access bound at all (a job, the console), a closed year's sections stay as they are.
    app()->forgetInstance(AccessContext::class);
    expect(refusedWith(fn () => app(SaveSection::class)->handle(['name' => 'Renamed'], $old->fresh())))->toBe($refusal)
        ->and(refusedWith(fn () => app(VoidSection::class)->handle($doomed->fresh() ?? $doomed)))->toBe($refusal);

    // The school admin may do all three.
    ActsInSchool::none();
    ActsInSchool::signedIn($a, $admin);
    expect(refusedWith(fn () => app(SaveSection::class)->handle(['name' => 'Renamed', 'class_facilitator_staff_id' => $staff->id], $old->fresh())))->toBeNull()
        ->and(refusedWith(fn () => app(VoidSection::class)->handle($doomed->fresh() ?? $doomed, 'Made by mistake')))->toBeNull()
        ->and($old->fresh()?->only(['name', 'class_facilitator_staff_id']))->toBe(['name' => 'Renamed', 'class_facilitator_staff_id' => $staff->id])
        ->and($doomed->fresh()?->status)->toBe(SectionStatus::Void);
});

it('shows a closed year\'s sections without an edit link or Void to anyone but a school admin', function (): void {
    [$a] = twoSchools();
    $admin = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    ActsInSchool::as($a);
    $closed = AcademicYear::factory()->closed()->create(['starts_on' => '2025-03-01', 'ends_on' => '2025-12-15']);
    $current = AcademicYear::factory()->current()->create(['starts_on' => '2026-03-01', 'ends_on' => '2026-12-15']);
    $old = Section::factory()->create(['academic_year_id' => $closed->id, 'name' => 'Old section']);
    $live = Section::factory()->create(['academic_year_id' => $current->id, 'name' => 'Live section']);
    $edit = fn (Section $section): string => "/setup/sections/{$section->id}/edit";
    $void = fn (Section $section): string => "askRowAction('void', '{$section->id}')";

    actAsSupport($a);
    // The closed year: listed, but read-only.
    $html = Livewire::withQueryParams(['year' => $closed->id])->test(SectionIndex::class)->assertSee('Old section')->html();
    expect($html)->not->toContain($edit($old))->and($html)->not->toContain($void($old));
    // The current year: as before.
    $html = Livewire::withQueryParams(['year' => $current->id])->test(SectionIndex::class)->assertSee('Live section')->html();
    expect($html)->toContain($edit($live))->and($html)->toContain($void($live));

    // Called anyway: the list refuses Void, the form refuses to open, and nothing changes.
    Livewire::withQueryParams(['year' => $closed->id])->test(SectionIndex::class)
        ->call('runRowAction', 'void', $old->id, 'not allowed here')->assertForbidden();
    Livewire::test(SectionForm::class, ['section' => $old])->assertForbidden();
    Livewire::test(SectionForm::class, ['section' => $live])->assertOk();
    expect($old->fresh()?->status)->toBe(SectionStatus::Active);

    // The school admin gets both on the closed year, and the form opens and saves.
    ActsInSchool::none();
    ActsInSchool::signedIn($a, $admin);
    $html = Livewire::withQueryParams(['year' => $closed->id])->test(SectionIndex::class)->html();
    expect($html)->toContain($edit($old))->and($html)->toContain($void($old));

    $form = Livewire::test(SectionForm::class, ['section' => $old])->assertOk()->set('name', 'Old renamed');

    // Opened by the admin, saved under an access that may not: the Action's refusal shows under the name.
    actAsSupport($a);
    $form->call('save')->assertHasErrors(['name']);
    expect(livewireErrors($form)->first('name'))->toBe(__('school.section.closed_year'))
        ->and($old->fresh()?->name)->toBe('Old section');

    ActsInSchool::none();
    ActsInSchool::signedIn($a, $admin);
    $form->call('save')->assertHasNoErrors();
    expect($old->fresh()?->name)->toBe('Old renamed');
});

it('lists sections in the classes\' order, then by name, and pages through ties both ways (M9)', function (): void {
    [$a, $b] = twoSchools();
    ActsInSchool::setupAdmin($a);
    $year = AcademicYear::factory()->current()->create(['name' => '2026', 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31']);
    // Created out of order: the class named first comes later in the school's order.
    $six = SchoolClass::factory()->create(['name' => 'VI', 'position' => 8]);
    $five = SchoolClass::factory()->create(['name' => 'V', 'position' => 7]);
    foreach ([$six, $five] as $class) {
        foreach (range(15, 1) as $n) {
            Section::factory()->create(['academic_year_id' => $year->id, 'class_id' => $class->id, 'name' => sprintf('S%02d', $n)]);
        }
    }
    // Another school's classes never join in.
    inSchool($b, fn () => SchoolClass::factory()->create(['position' => 1]));

    $label = fn (Testable $index): array => array_map(function ($row): string {
        return $row instanceof Section ? ($row->schoolClass->name ?? '').'-'.$row->name : '';
    }, ($index->viewData('table') instanceof TableView ? $index->viewData('table')->rows : []));
    $expected = [...array_map(fn (int $n): string => sprintf('V-S%02d', $n), range(1, 15)), ...array_map(fn (int $n): string => sprintf('VI-S%02d', $n), range(1, 15))];

    $index = Livewire::test(SectionIndex::class);
    $first = $label($index);
    expect($first)->toBe(array_slice($expected, 0, 25));

    $table = $index->viewData('table');
    $index->call('goToCursor', $table instanceof TableView ? $table->nextCursor : null);
    expect($label($index))->toBe(array_slice($expected, 25));

    $table = $index->viewData('table');
    $index->call('goToCursor', $table instanceof TableView ? $table->previousCursor : null);
    expect($label($index))->toBe($first);

    // The other way round, from the class's header (the default sort, so one click flips it).
    $index->call('goToCursor', null)->call('sortBy', 'class_id');
    expect($index->get('direction'))->toBe('desc')
        ->and($label($index))->toBe(array_slice(array_reverse($expected), 0, 25));
    $table = $index->viewData('table');
    $index->call('goToCursor', $table instanceof TableView ? $table->nextCursor : null);
    expect($label($index))->toBe(array_slice(array_reverse($expected), 25));

    // A forged cursor whose class position is not an integer is refused, not an error.
    $forged = (new Cursor(['class_position' => 'x', 'name' => 'S01', 'id' => (string) $year->id]))->encode();
    $index->call('goToCursor', $forged);
    expect($index->get('cursor'))->toBeNull();
});
