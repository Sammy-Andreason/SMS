<?php

declare(strict_types=1);

use App\Modules\School\ClosureKind;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** A school's holidays and breaks: days its calendar is closed, both ends included. Closures may overlap. */
    public function up(): void
    {
        Schema::create('school_closures', function (Blueprint $table) {
            $table->tenant();
            $table->text('name');
            $table->enum_check('kind', ClosureKind::class);
            $table->date('first_day');
            $table->date('last_day');
            $table->checkConstraint('days_check', 'last_day >= first_day');
            $table->index(['school_id', 'first_day']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('school_closures');
    }
};
