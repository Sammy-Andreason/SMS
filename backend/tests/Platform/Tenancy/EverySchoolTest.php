<?php

declare(strict_types=1);

use App\Platform\Authorization\Models\SchoolRole;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\EverySchool;
use App\Platform\Tenancy\Models\School;
use App\Platform\Tenancy\SchoolSwitchInTransaction;
use Illuminate\Support\Facades\DB;

// EverySchool walks every school, active or not, one transaction each; a failure stops the run (ruling R18).

it('stops EverySchool at the first school that throws, rolls that school back and lets the error out', function (): void {
    $first = School::factory()->createQuietly(['slug' => 'zz-every-1']);
    $broken = School::factory()->createQuietly(['slug' => 'zz-every-2']);
    $later = School::factory()->createQuietly(['slug' => 'zz-every-3']);
    $ran = [];

    // A full closure, not fn: an arrow function would capture $ran by value.
    $run = function () use ($broken, &$ran): int {
        return EverySchool::each(function (School $school) use ($broken, &$ran): void {
            $ran[] = $school->slug;
            // A write in the school, then a failure: the school's transaction is rolled back.
            SchoolRole::factory()->create(['name' => 'Made in '.$school->slug]);
            expect(app(CurrentSchool::class)->id())->toBe($school->id);
            if ($school->is($broken)) {
                throw new RuntimeException('broken school');
            }
        });
    };

    expect($run)->toThrow(RuntimeException::class, 'broken school');
    $ours = array_values(array_filter($ran, fn (string $slug): bool => str_starts_with($slug, 'zz-every-')));
    expect($ours)->toBe(['zz-every-1', 'zz-every-2'])
        ->and(inSchool($first, fn (): int => SchoolRole::query()->count()))->toBe(1)
        ->and(inSchool($broken, fn (): int => SchoolRole::query()->count()))->toBe(0)
        ->and(inSchool($later, fn (): int => SchoolRole::query()->count()))->toBe(0)
        ->and(app(CurrentSchool::class)->get())->toBeNull();
});

it('counts every school EverySchool ran, active or not, in slug order', function (): void {
    School::factory()->createQuietly(['slug' => 'zz-count-b', 'is_active' => false]);
    School::factory()->createQuietly(['slug' => 'zz-count-a']);
    $seen = [];

    $count = EverySchool::each(function (School $school) use (&$seen): void {
        $seen[] = $school->slug;
    });

    expect($count)->toBe(School::query()->count())
        ->and(array_values(array_filter($seen, fn (string $slug): bool => str_starts_with($slug, 'zz-count-'))))->toBe(['zz-count-a', 'zz-count-b']);
});

it('refuses to run EverySchool inside a transaction', function (): void {
    expect(fn () => DB::transaction(fn () => EverySchool::each(fn (School $school) => null)))
        ->toThrow(SchoolSwitchInTransaction::class);
});
