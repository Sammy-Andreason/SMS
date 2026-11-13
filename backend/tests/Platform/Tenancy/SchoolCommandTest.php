<?php

declare(strict_types=1);

use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Exceptions;
use Tests\Fixtures\Console\FixtureSchoolCommand;

beforeEach(function (): void {
    FixtureSchoolCommand::$ran = [];
    FixtureSchoolCommand::$failFor = null;
    Artisan::registerCommand(new FixtureSchoolCommand);
});

it('requires --school or --all-schools', function () {
    expect(Artisan::call('fixture:school'))->toBe(2);
    expect(Artisan::call('fixture:school', ['--school' => 'x', '--all-schools' => true]))->toBe(2);

    expect(FixtureSchoolCommand::$ran)->toBeEmpty();
});

it('runs for one school, in that school, and restores no school afterwards', function () {
    [$a] = twoSchools();

    expect(Artisan::call('fixture:school', ['--school' => $a->slug]))->toBe(0);

    expect(FixtureSchoolCommand::$ran)->toBe([['slug' => $a->slug, 'current' => $a->id]]);
    expect(app(CurrentSchool::class)->id())->toBeNull();
    expect(dbSchoolSetting())->toBe('');
});

it('runs once per active school with --all-schools', function () {
    [$a, $b] = twoSchools();
    $inactive = School::factory()->create(['is_active' => false]);

    expect(Artisan::call('fixture:school', ['--all-schools' => true]))->toBe(0);

    $ran = collect(FixtureSchoolCommand::$ran);
    $slugs = $ran->pluck('slug')->all();
    // Exactly once each, in slug order, and never the inactive school.
    $expected = [$a->slug, $b->slug];
    sort($expected);
    expect($slugs)->toBe($expected);
    expect(in_array($inactive->slug, $slugs, true))->toBeFalse();
    expect($ran->every(fn (array $r): bool => $r['current'] === School::query()->where('slug', $r['slug'])->value('id')))->toBeTrue();
    expect(app(CurrentSchool::class)->id())->toBeNull();
});

it('refuses an unknown slug', function () {
    expect(Artisan::call('fixture:school', ['--school' => 'no-such-school']))->toBe(1);

    expect(FixtureSchoolCommand::$ran)->toBeEmpty();
});

it('carries on with the other schools when one fails under --all-schools, and exits non-zero', function () {
    [$a, $b] = twoSchools();
    $slugs = [$a->slug, $b->slug];
    sort($slugs);
    // The first school in slug order fails: one bad school must not block the nightly run for the rest.
    FixtureSchoolCommand::$failFor = $slugs[0];
    Exceptions::fake();

    expect(Artisan::call('fixture:school', ['--all-schools' => true]))->toBe(1);

    expect(collect(FixtureSchoolCommand::$ran)->pluck('slug')->all())->toBe([$slugs[1]]);
    expect(Artisan::output())->toContain($slugs[0]);
    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === "fixture failure for {$slugs[0]}");
    expect(app(CurrentSchool::class)->id())->toBeNull()->and(dbSchoolSetting())->toBe('');
});

it('lets the exception out when a single school was asked for', function () {
    [$a] = twoSchools();
    FixtureSchoolCommand::$failFor = $a->slug;

    expect(fn () => Artisan::call('fixture:school', ['--school' => $a->slug]))->toThrow(RuntimeException::class, 'fixture failure');
    expect(app(CurrentSchool::class)->id())->toBeNull();
});
