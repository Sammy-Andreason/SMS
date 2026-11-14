<?php

declare(strict_types=1);

use App\Platform\Authorization\Role;
use App\Platform\Ui\Table\Column;
use App\Platform\Ui\Table\SelectFilter;
use App\Platform\Ui\Table\TableView;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Fixtures\Livewire\FixtureTable;
use Tests\Fixtures\Models\FixtureParent;
use Tests\Fixtures\Ui\DefaultFilterTable;
use Tests\Support\ActsInSchool;
use Tests\Support\Fixtures;

beforeEach(function (): void {
    Fixtures::enable();
});

afterEach(function (): void {
    ActsInSchool::none();
});

/** @param  Testable<FixtureTable>  $component */
function tableOf(Testable $component): TableView
{
    $table = $component->viewData('table');

    return $table instanceof TableView ? $table : throw new LogicException('The component did not render a table.');
}

/**
 * @param  Testable<FixtureTable>  $component
 * @return list<string> ids of the rows on the current page
 */
function rowIds(Testable $component): array
{
    return array_map(fn ($row): string => is_string($key = $row->getKey()) ? $key : '', tableOf($component)->rows);
}

/**
 * @param  Testable<FixtureTable>  $component
 * @return list<string>
 */
function rowNames(Testable $component): array
{
    return array_map(fn ($row): string => $row instanceof FixtureParent ? $row->name : '', tableOf($component)->rows);
}

it('searches, filters and pages with a cursor', function (): void {
    [$a, $b] = twoSchools();
    $user = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    inSchool($a, function (): void {
        // Thirty rows tie on the sort column: only the id tie-breaker keeps the two pages apart.
        FixtureParent::factory()->count(30)->create(['name' => 'alpha', 'status' => 'open']);
        FixtureParent::factory()->count(3)->create(['name' => 'beta', 'status' => 'closed']);
        FixtureParent::factory()->create(['name' => '100% sure_thing', 'status' => 'open']);
    });
    inSchool($b, fn () => FixtureParent::factory()->create(['name' => 'alpha in another school']));
    ActsInSchool::signedIn($a, $user);

    $table = Livewire::test(FixtureTable::class);
    $first = rowIds($table);
    expect($first)->toHaveCount(25);

    $next = tableOf($table)->nextCursor;
    expect($next)->toBeString();
    $table->call('goToCursor', $next);
    $second = rowIds($table);

    // Every row once, none twice, and nothing from school B.
    expect($second)->toHaveCount(9)
        ->and(array_intersect($first, $second))->toBe([])
        ->and(count(array_unique([...$first, ...$second])))->toBe(34)
        ->and(tableOf($table)->nextCursor)->toBeNull();
    $table->call('goToCursor', tableOf($table)->previousCursor);
    expect(rowIds($table))->toBe($first);

    // Search (ilike on searchable columns) starts again from the first page.
    $table->set('search', 'BET');
    expect(rowNames($table))->toBe(['beta', 'beta', 'beta'])->and($table->get('cursor'))->toBeNull();
    // % and _ are literal, not wildcards.
    $table->set('search', '%');
    expect(rowNames($table))->toBe(['100% sure_thing']);
    $table->set('search', 'b_t');
    expect(rowNames($table))->toBe([]);
    $table->set('search', 'another school');
    expect(rowNames($table))->toBe([]);

    // A filter applies only a declared key and a declared value.
    $table->set('search', '')->set('filterValues', ['status' => 'closed']);
    expect(rowNames($table))->toBe(['beta', 'beta', 'beta']);
    $table->set('filterValues', ['status' => 'bogus', 'nope' => 'x']);
    expect(rowIds($table))->toHaveCount(25);
    // Changing one filter (a nested path) also starts again from the first page.
    $table->call('goToCursor', tableOf($table)->nextCursor)->set('filterValues.status', 'open');
    expect($table->get('cursor'))->toBeNull();
    $table->set('filterValues', ['status' => 'bogus', 'nope' => 'x']);

    // Sorting is limited to sortable columns and still pages correctly the other way round.
    $table->call('sortBy', 'name');
    expect(rowNames($table)[0])->toBe('beta');
    $table->call('sortBy', 'status');
    expect($table->get('sort'))->toBe('name');

    // A garbage cursor (it is URL state) is ignored, not an error.
    $table->call('goToCursor', 'not-a-cursor');
    expect(rowIds($table))->toHaveCount(25)->and($table->get('cursor'))->toBeNull();
});

it('searches word by word: each word must match some search key, in any order (fix N4)', function (): void {
    [$a] = twoSchools();
    $user = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    inSchool($a, function (): void {
        FixtureParent::factory()->create(['name' => '100% sure_thing', 'status' => 'open']);
        FixtureParent::factory()->create(['name' => 'sure enough', 'status' => 'open']);
    });
    ActsInSchool::signedIn($a, $user);

    $table = Livewire::test(FixtureTable::class);
    foreach (['sure 100%' => ['100% sure_thing'], '  THING   sure ' => ['100% sure_thing'], 'sure' => ['100% sure_thing', 'sure enough'], 'sure nothing' => [], 'b_t sure' => []] as $term => $names) {
        $table->set('search', $term);
        expect(rowNames($table))->toEqualCanonicalizing($names);
    }
});

it('keeps search, filters and the cursor in the URL', function (): void {
    [$a] = twoSchools();
    $user = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    inSchool($a, function (): void {
        FixtureParent::factory()->create(['name' => 'kept', 'status' => 'closed']);
        FixtureParent::factory()->create(['name' => 'kept too', 'status' => 'open']);
    });
    ActsInSchool::signedIn($a, $user);

    /** @var Testable<FixtureTable> $table */
    $table = Livewire::withQueryParams(['search' => 'kept', 'filterValues' => ['status' => 'closed']])->test(FixtureTable::class);

    expect(rowNames($table))->toBe(['kept']);
});

it('shows the empty state when nothing matches', function (): void {
    [$a] = twoSchools();
    $user = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    inSchool($a, fn () => FixtureParent::factory()->create(['name' => 'present']));
    ActsInSchool::signedIn($a, $user);

    Livewire::test(FixtureTable::class)
        ->assertSee('present')
        ->assertDontSee(__('ui.table.empty_title'))
        ->set('search', 'absent')
        ->assertSee(__('ui.table.empty_title'))
        ->assertSee(__('ui.table.empty_body'));
});

it('loads a row-action target through the scoped query, so another school\'s id is 404', function (): void {
    [$a, $b] = twoSchools();
    $user = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    $ours = inSchool($a, fn (): FixtureParent => FixtureParent::factory()->create(['status' => 'open']));
    $theirs = inSchool($b, fn (): FixtureParent => FixtureParent::factory()->create(['status' => 'open']));
    ActsInSchool::signedIn($a, $user);

    Livewire::test(FixtureTable::class)->call('runRowAction', 'close', $theirs->id, 'a good reason')->assertNotFound();
    Livewire::test(FixtureTable::class)->call('askRowAction', 'close', $theirs->id)->assertNotFound();
    Livewire::test(FixtureTable::class)->call('runRowAction', 'close', 'not-a-uuid', 'a good reason')->assertNotFound();
    Livewire::test(FixtureTable::class)->call('runRowAction', 'nope', $ours->id, 'a good reason')->assertNotFound();
    // Positive control: the same call on A's own row goes through the action.
    Livewire::test(FixtureTable::class)->call('runRowAction', 'close', $ours->id, 'a good reason')->assertOk();

    ActsInSchool::none();
    expect(inSchool($b, fn () => FixtureParent::query()->whereKey($theirs->id)->value('status')))->toBe('open')
        ->and(inSchool($a, fn () => FixtureParent::query()->whereKey($ours->id)->value('status')))->toBe('closed');
});

it('hides a row action the user lacks permission for and refuses it if called anyway', function (): void {
    [$a] = twoSchools();
    $admin = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    // Facilitators may view fixture things but not create (close) them.
    $facilitator = ActsInSchool::userWithRole($a, Role::Facilitator);
    $open = inSchool($a, fn (): FixtureParent => FixtureParent::factory()->create(['name' => 'open one', 'status' => 'open']));
    $closed = inSchool($a, fn (): FixtureParent => FixtureParent::factory()->create(['name' => 'closed one', 'status' => 'closed']));

    ActsInSchool::signedIn($a, $admin);
    Livewire::test(FixtureTable::class)->assertSee('fixture.action.close');
    // Not visible for a row it does not apply to, and refused there too.
    Livewire::test(FixtureTable::class)->set('search', 'closed one')->assertDontSee('fixture.action.close');
    Livewire::test(FixtureTable::class)->call('runRowAction', 'close', $closed->id, 'a good reason')->assertForbidden();
    ActsInSchool::none();

    ActsInSchool::signedIn($a, $facilitator);
    Livewire::test(FixtureTable::class)->assertSee('open one')->assertDontSee('fixture.action.close');
    Livewire::test(FixtureTable::class)->call('askRowAction', 'close', $open->id)->assertForbidden();
    Livewire::test(FixtureTable::class)->call('runRowAction', 'close', $open->id, 'a good reason')->assertForbidden();
    ActsInSchool::none();

    expect(inSchool($a, fn () => FixtureParent::query()->whereKey($open->id)->value('status')))->toBe('open');
});

it('refuses every row action when no school access is bound', function (): void {
    [$a] = twoSchools();
    $open = inSchool($a, fn (): FixtureParent => FixtureParent::factory()->create(['status' => 'open']));
    ActsInSchool::as($a);

    Livewire::test(FixtureTable::class)->call('runRowAction', 'close', $open->id, 'a good reason')->assertForbidden();
});

it('keeps "All" on a filter with a default as a value of its own, so it survives in the URL', function (): void {
    [$a] = twoSchools();
    $user = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    inSchool($a, function (): void {
        FixtureParent::factory()->create(['name' => 'plain', 'status' => 'open']);
        FixtureParent::factory()->create(['name' => 'shut', 'status' => 'closed']);
    });
    ActsInSchool::signedIn($a, $user);

    $names = function (array $filterValues): array {
        /** @var Testable<FixtureTable> $table */
        $table = Livewire::withQueryParams(['filterValues' => $filterValues])->test(DefaultFilterTable::class);

        return rowNames($table);
    };

    // No value: the default. "all": everything, and it is a real value, so Livewire keeps it in the URL (an empty
    // value is dropped from the URL after the next update, and a reload then fell back to the default).
    expect($names([]))->toBe(['plain'])
        ->and($names(['status' => 'all']))->toBe(['plain', 'shut'])
        ->and($names(['status' => 'closed']))->toBe(['shut'])
        // An explicit empty value still means all (links made before the sentinel).
        ->and($names(['status' => '']))->toBe(['plain', 'shut']);

    $html = Livewire::test(DefaultFilterTable::class)->html();
    $select = fn (string $key): string => Str::betweenFirst($html, 'wire:model.live="filterValues.'.$key.'"', '</select>');

    // The defaulted filter's "All" option carries the sentinel; a filter without a default keeps the empty value.
    expect($select('status'))->toContain('<option value="all">'.__('ui.table.all').'</option>')
        ->and($select('status'))->not->toContain('<option value="">')
        ->and($select('name'))->toContain('<option value="">'.__('ui.table.all').'</option>');

    Livewire::test(DefaultFilterTable::class)->set('filterValues.status', 'all')->assertSee('shut')->assertSee('plain');
});

it('refuses a filter that uses the reserved "all" as one of its own values', function (): void {
    $filter = SelectFilter::make('kind', 'x', fn (): array => ['all' => 'x', 'some' => 'y'], fn () => null);

    expect(fn () => $filter->options())->toThrow(LogicException::class);
});

it('prints a filter\'s literal labels as they are, and translates the others', function (): void {
    [$a] = twoSchools();
    ActsInSchool::signedIn($a, ActsInSchool::userWithRole($a, Role::SchoolAdmin));

    $html = Livewire::test(DefaultFilterTable::class)->html();

    // A class named like a translation key is still shown by its name.
    expect($html)->toContain('<option value="ui.form.save">ui.form.save</option>')
        ->and($html)->not->toContain('<option value="ui.form.save">'.__('ui.form.save').'</option>');
});

it('clears a refused row action\'s message on the next search, sort, page, filter or dialog', function (string $method, array $params): void {
    [$a] = twoSchools();
    $user = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    $locked = inSchool($a, fn (): FixtureParent => FixtureParent::factory()->create(['name' => 'locked', 'status' => 'open']));
    $other = inSchool($a, fn (): FixtureParent => FixtureParent::factory()->create(['name' => 'other', 'status' => 'open']));
    ActsInSchool::signedIn($a, $user);

    $table = Livewire::test(FixtureTable::class)->call('runRowAction', 'close', $locked->id, 'a good reason');
    $table->assertHasErrors('rowAction');
    $table->assertSee('fixture.things.locked');

    $params = array_map(fn (mixed $value): mixed => $value === ':other' ? $other->id : $value, $params);
    $method === 'set' ? $table->set(...$params) : $table->call($method, ...$params);

    $table->assertHasNoErrors('rowAction');
    $table->assertDontSee('fixture.things.locked');
})->with([
    'search' => ['set', ['search', 'oth']],
    'filter' => ['set', ['filterValues.status', 'open']],
    'sort' => ['sortBy', ['name']],
    'page' => ['goToCursor', [null]],
    'opening a dialog' => ['askRowAction', ['close', ':other']],
    'cancelling a dialog' => ['cancelRowAction', []],
]);

it('formats a date column the same way everywhere', function (): void {
    $row = new FixtureParent;
    $row->setRawAttributes(['created_at' => '2026-03-01 00:00:00', 'updated_at' => null]);

    expect(Column::date('created_at', 'x')->text($row))->toBe('1 Mar 2026')
        ->and(Column::date('updated_at', 'x')->text($row))->toBe('');
});
