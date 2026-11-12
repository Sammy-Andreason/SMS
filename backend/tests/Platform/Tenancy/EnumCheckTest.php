<?php

declare(strict_types=1);

use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\Models\FixtureParent;
use Tests\Fixtures\Models\FixtureStatus;

it('rejects a value outside the PHP enum cases', function (): void {
    app(CurrentSchool::class)->set(School::factory()->create());

    foreach (FixtureStatus::cases() as $case) {
        expect(FixtureParent::create(['name' => $case->value, 'status' => $case->value])->status)->toBe($case->value);
    }

    expect(FixtureParent::create(['name' => 'default'])->refresh()->status)->toBe('open');

    expect(fn () => DB::transaction(fn () => FixtureParent::create(['name' => 'bad', 'status' => 'archived'])))
        ->toThrow(QueryException::class, 'fixture_parents_status_check');
});
