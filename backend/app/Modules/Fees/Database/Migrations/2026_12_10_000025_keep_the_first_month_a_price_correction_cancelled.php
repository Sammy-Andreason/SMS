<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * C11 fix round 3 (re-review P1; 000022 to 000024 have run and are not edited): a correction that cancelled part of
     * the charge (a cheaper class) keeps the first month it was for (the months from it to the charge's last), so a
     * later correction knows how much of it falls in the months not yet past then. A first of month.
     */
    public function up(): void
    {
        Schema::table('fee_class_acceptances', function (Blueprint $table) {
            $table->date('months_from')->nullable();
            $table->checkConstraint('months_from_first_of_month', 'months_from is null or extract(day from months_from) = 1');
        });
    }

    public function down(): void
    {
        Schema::table('fee_class_acceptances', function (Blueprint $table) {
            $table->dropCheckConstraint('months_from_first_of_month');
            $table->dropColumn('months_from');
        });
    }
};
