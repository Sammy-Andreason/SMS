<?php

declare(strict_types=1);

use App\Platform\Database\DefinerFunctions;
use Illuminate\Database\Migrations\Migration;

// Test-only: proves the definer-function mechanism over the fixture tenant table
// without adding a sixth real function. `fixture_` names pass the allow-list in testing only.
return new class extends Migration
{
    public function up(): void
    {
        DefinerFunctions::allowLookup('fixture_parents');
        DefinerFunctions::create(
            'fixture_all_parents',
            '',
            'table (school_id uuid, name text)',
            'select fixture_parents.school_id, fixture_parents.name from fixture_parents',
        );
    }

    public function down(): void
    {
        DefinerFunctions::drop('fixture_all_parents', '');
    }
};
