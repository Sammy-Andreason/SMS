<?php

declare(strict_types=1);

use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\MissingSchoolContext;
use App\Platform\Tenancy\Models\School;
use App\Platform\Tenancy\SchoolClock;
use Illuminate\Support\Carbon;

it('gives today in the school time zone, not UTC', function (): void {
    Carbon::setTestNow('2026-03-01 20:30:00 UTC');
    app(CurrentSchool::class)->set(School::factory()->create(['timezone' => 'Asia/Thimphu']));

    $today = app(SchoolClock::class)->today();

    expect($today->toDateString())->toBe('2026-03-02')
        ->and($today->timezoneName)->toBe('Asia/Thimphu');
});

it('follows the time zone of whichever school is current', function (): void {
    Carbon::setTestNow('2026-03-01 20:30:00 UTC');
    $honolulu = School::factory()->create(['timezone' => 'Pacific/Honolulu']);

    app(CurrentSchool::class)->set($honolulu);

    expect(app(SchoolClock::class)->today()->toDateString())->toBe('2026-03-01');
});

it('gives now as a UTC instant', function (): void {
    Carbon::setTestNow('2026-03-01 20:30:00 UTC');
    app(CurrentSchool::class)->set(School::factory()->create());

    $now = app(SchoolClock::class)->now();

    expect($now->timezoneName)->toBe('UTC')
        ->and($now->toDateTimeString())->toBe('2026-03-01 20:30:00');
});

it('refuses to name a day when no school is set', function (): void {
    expect(fn () => app(SchoolClock::class)->today())->toThrow(MissingSchoolContext::class);
});
