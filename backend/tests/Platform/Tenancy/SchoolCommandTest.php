<?php

declare(strict_types=1);

use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Facades\Artisan;
use Tests\Fixtures\Console\FixtureSchoolCommand;

beforeEach(function (): void {
    FixtureSchoolCommand::$ran = [];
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
    expect($slugs)->toContain($a->slug, $b->slug);
    expect(in_array($inactive->slug, $slugs, true))->toBeFalse();
    expect($ran->every(fn (array $r): bool => $r['current'] === School::query()->where('slug', $r['slug'])->value('id')))->toBeTrue();
    expect(app(CurrentSchool::class)->id())->toBeNull();
});

it('refuses an unknown slug', function () {
    expect(Artisan::call('fixture:school', ['--school' => 'no-such-school']))->toBe(1);

    expect(FixtureSchoolCommand::$ran)->toBeEmpty();
});
