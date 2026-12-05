<?php

declare(strict_types=1);

use App\Modules\People\Models\Staff;
use App\Modules\People\Models\Student;
use App\Platform\Authorization\Role;
use App\Platform\Settings\Actions\SwitchModule;
use App\Platform\Ui\PartyLabels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ActsInSchool;
use Tests\Support\Fixtures;

/*
 * The names of a control account's parties (L2 fix round, Important 1): the ledger keeps a party's kind and id only,
 * so each module that is on names the parties of a kind it owns (manifest partyLabels); People names students. An id
 * no module names is shown by its kind and the end of its id.
 */

afterEach(function (): void {
    ActsInSchool::none();
});

it('names students by name and admission number, one read for the batch, never another school\'s', function (): void {
    [$a, $b] = twoSchools();
    $theirs = inSchool($b, fn (): Student => Student::factory()->create(['first_name' => 'Karma', 'last_name' => 'Wangmo']));
    ActsInSchool::as($a);
    $pema = Student::factory()->create(['first_name' => 'Pema', 'last_name' => 'Dorji', 'admission_no' => '2026-014']);
    $sonam = Student::factory()->create(['first_name' => 'Sonam', 'last_name' => 'Choden', 'admission_no' => '2026-015']);
    $unknown = (string) Str::uuid7();

    DB::enableQueryLog();
    $labels = app(PartyLabels::class)->for('student', [$pema->id, $sonam->id, $unknown, $theirs->id, $pema->id]);
    $reads = array_filter(DB::getQueryLog(), fn (array $query): bool => str_contains($query['query'], '"students"'));
    DB::disableQueryLog();

    // In the order asked, each once; the unknown id and the other school's student by kind and the end of the id.
    expect($labels)->toBe([
        $pema->id => 'Pema Dorji (2026-014)',
        $sonam->id => 'Sonam Choden (2026-015)',
        $unknown => 'Student '.substr($unknown, -8),
        $theirs->id => 'Student '.substr($theirs->id, -8),
    ])->and($reads)->toHaveCount(1);

    // A kind no module names, and an empty batch.
    expect(app(PartyLabels::class)->for('staff', [$pema->id]))->toBe([$pema->id => 'Staff '.substr($pema->id, -8)])
        ->and(app(PartyLabels::class)->for('student', []))->toBe([]);
});

it('asks a module only while it is on, and falls back to the kind and id while it is off', function (): void {
    Fixtures::enableSwitchableModules();
    [$a] = twoSchools();
    $supplier = (string) Str::uuid7();
    ActsInSchool::signedIn($a, ActsInSchool::userWithRole($a, Role::SchoolAdmin));

    // Anchor (a fixture module) names suppliers, but it is off.
    expect(app(PartyLabels::class)->for('supplier', [$supplier]))->toBe([$supplier => 'Supplier '.substr($supplier, -8)]);

    app(SwitchModule::class)->handle('anchor', true);
    expect(app(PartyLabels::class)->for('supplier', [$supplier]))->toBe([$supplier => 'Fixture supplier '.$supplier]);
});

it('knows only the parties a module names: never an id no module knows, nor another school\'s (L3 review I2)', function (): void {
    [$a, $b] = twoSchools();
    $theirs = inSchool($b, fn (): Student => Student::factory()->create());
    ActsInSchool::as($a);
    $pema = Student::factory()->create();
    $unknown = (string) Str::uuid7();

    expect(app(PartyLabels::class)->known('student', [$unknown, $pema->id, $theirs->id, $pema->id]))->toBe([$pema->id])
        ->and(app(PartyLabels::class)->known('staff', [$pema->id]))->toBe([])
        ->and(app(PartyLabels::class)->known('student', []))->toBe([]);
});

it('names staff by name and staff number, one read for the batch, never another school\'s (L3 re-review m1)', function (): void {
    [$a, $b] = twoSchools();
    $theirs = inSchool($b, fn (): Staff => Staff::factory()->create());
    ActsInSchool::as($a);
    $karma = Staff::factory()->create(['name' => 'Karma Wangdi', 'staff_no' => 'ST-07']);
    $dechen = Staff::factory()->create(['name' => 'Dechen Lhamo', 'staff_no' => null]);

    DB::enableQueryLog();
    $labels = app(PartyLabels::class)->for('staff', [$karma->id, $dechen->id, $theirs->id]);
    $reads = array_filter(DB::getQueryLog(), fn (array $query): bool => str_contains($query['query'], '"staff"'));
    DB::disableQueryLog();

    expect($labels)->toBe([$karma->id => 'Karma Wangdi (ST-07)', $dechen->id => 'Dechen Lhamo', $theirs->id => 'Staff '.substr($theirs->id, -8)])
        ->and($reads)->toHaveCount(1)
        ->and(app(PartyLabels::class)->known('staff', [$karma->id, $theirs->id]))->toBe([$karma->id]);
});

it('finds students and staff by name or number for the party picker, never another school\'s (phase L review I1)', function (): void {
    [$a, $b] = twoSchools();
    inSchool($b, function (): void {
        Student::factory()->create(['first_name' => 'Pema', 'last_name' => 'Wangmo', 'admission_no' => '2026-099']);
        Staff::factory()->create(['name' => 'Karma Tshering']);
    });
    ActsInSchool::as($a);
    $pema = Student::factory()->create(['first_name' => 'Pema', 'last_name' => 'Dorji', 'admission_no' => '2026-014']);
    $sonam = Student::factory()->create(['first_name' => 'Sonam', 'last_name' => 'Pema', 'admission_no' => '2026-015']);
    Student::factory()->create(['first_name' => 'Tandin', 'last_name' => 'Zangmo', 'admission_no' => '2026-016']);
    $karma = Staff::factory()->create(['name' => 'Karma Wangdi', 'staff_no' => 'ST-07']);
    Staff::factory()->create(['name' => 'Karma Archived', 'archived_at' => now()]);
    $labels = app(PartyLabels::class);

    // By any word of the name, or the number from its start; each word must match; in the current school only.
    expect($labels->search('student', 'pema', 10))->toBe([$pema->id => 'Pema Dorji (2026-014)', $sonam->id => 'Sonam Pema (2026-015)'])
        ->and($labels->search('student', 'pema dor', 10))->toBe([$pema->id => 'Pema Dorji (2026-014)'])
        ->and($labels->search('student', '2026-015', 10))->toBe([$sonam->id => 'Sonam Pema (2026-015)'])
        ->and($labels->search('student', 'pema', 1))->toHaveCount(1)
        // Staff by name or staff number; an archived member is not offered.
        ->and($labels->search('staff', 'karma', 10))->toBe([$karma->id => 'Karma Wangdi (ST-07)'])
        ->and($labels->search('staff', 'st-0', 10))->toBe([$karma->id => 'Karma Wangdi (ST-07)'])
        // A wildcard is taken literally; nothing typed finds nothing; a kind no module names finds nothing.
        ->and($labels->search('student', '%', 10))->toBe([])
        ->and($labels->search('student', '  ', 10))->toBe([])
        ->and($labels->search('supplier', 'pema', 10))->toBe([]);
});

it('searches a module only while it is on (phase L review I1)', function (): void {
    Fixtures::enableSwitchableModules();
    [$a] = twoSchools();
    ActsInSchool::signedIn($a, ActsInSchool::userWithRole($a, Role::SchoolAdmin));

    expect(app(PartyLabels::class)->search('supplier', 'stationers', 10))->toBe([]);
    app(SwitchModule::class)->handle('anchor', true);
    expect(app(PartyLabels::class)->search('supplier', 'stationers', 10))->toBe(['fixture-stationers' => 'Fixture supplier stationers']);
});
