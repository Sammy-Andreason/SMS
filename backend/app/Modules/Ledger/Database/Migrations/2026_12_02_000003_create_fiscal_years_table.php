<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The school's financial years (design 3.11), each twelve months from a first of the month (D35: the first
     * year's start is chosen in Books setup; later years follow on). Years of one school never overlap, and a
     * year's dates never move once written.
     */
    public function up(): void
    {
        Schema::create('fiscal_years', function (Blueprint $table) {
            $table->tenant();
            $table->text('name');
            $table->date('starts_on');
            $table->date('ends_on');

            $table->unique(['school_id', 'name']);
            $table->noOverlappingDates('starts_on', 'ends_on');
            $table->checkConstraint('starts_on_first_of_month', 'extract(day from starts_on) = 1');
            $table->checkConstraint('ends_after_start', 'ends_on > starts_on');
        });

        Schema::table('fiscal_years', function (Blueprint $table) {
            $table->immutableColumns(['starts_on', 'ends_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fiscal_years');
    }
};
