<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** What CreateFiscalYear makes, held by the database too: a year is exactly twelve months, a month starts on the 1st. */
    public function up(): void
    {
        Schema::table('fiscal_years', function (Blueprint $table) {
            $table->checkConstraint('twelve_months', "ends_on = (starts_on + interval '1 year' - interval '1 day')::date");
        });

        Schema::table('fiscal_periods', function (Blueprint $table) {
            $table->checkConstraint('starts_on_first_of_month', 'extract(day from starts_on) = 1');
        });
    }

    public function down(): void
    {
        Schema::table('fiscal_periods', function (Blueprint $table) {
            $table->dropCheckConstraint('starts_on_first_of_month');
        });

        Schema::table('fiscal_years', function (Blueprint $table) {
            $table->dropCheckConstraint('twelve_months');
        });
    }
};
