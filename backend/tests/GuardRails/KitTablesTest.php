<?php

declare(strict_types=1);

use App\Modules\School\Livewire\AcademicYears\Index as YearIndex;
use Tests\Fixtures\Ui\NullableSortTable;
use Tests\Support\ActsInSchool;
use Tests\Support\KitTables;
use Tests\Support\LivewireWalker;

afterEach(function (): void {
    ActsInSchool::none();
});

/**
 * Cursor paging compares the sort value, and a NULL never compares, so a nullable sortable column silently drops
 * rows from the next page. Every kit screen's sortable columns must be NOT NULL in the schema.
 */
it('sorts every kit table only on NOT NULL columns of its own table', function (): void {
    [$a] = twoSchools();
    ActsInSchool::as($a);

    $tables = KitTables::components(LivewireWalker::components());
    expect($tables)->toContain(YearIndex::class);

    expect(KitTables::nullableSortColumns($tables))->toBe([]);
});

it('catches a kit table that sorts on a nullable or a missing column, by default too, own or joined (canary)', function (): void {
    [$a] = twoSchools();
    ActsInSchool::as($a);

    expect(KitTables::nullableSortColumns([NullableSortTable::class]))->toBe([
        NullableSortTable::class.' sorts on [archived_at], which is nullable in [fixture_audited]',
        NullableSortTable::class.' sorts on [no_such_column], which is missing from [fixture_audited]',
        // Joined sorts: a nullable value in the joined table, then a nullable own key to join on and to sort next.
        NullableSortTable::class.' sorts on [cid], which is nullable in [fixture_audited]',
        NullableSortTable::class.' sorts on [cid], which is nullable in [fixture_audited]',
        NullableSortTable::class.' sorts on [archived_at], which is nullable in [fixture_audited]',
        NullableSortTable::class.' sorts on [cid], which is nullable in [fixture_audited]',
    ]);
});
