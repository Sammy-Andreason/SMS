<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * C15 fix round 1, review I2 (Task 16's expiry carried over): when an opening balances import not committed within
     * seven days was expired (Jobs\ExpireOpeningImports): its rows and upload purged, failed once.
     */
    public function up(): void
    {
        Schema::table('fee_opening_imports', function (Blueprint $table) {
            $table->timestampTz('expired_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('fee_opening_imports', function (Blueprint $table) {
            $table->dropColumn('expired_at');
        });
    }
};
