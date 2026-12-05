<?php

declare(strict_types=1);

use App\Platform\Identity\Phone;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A supplier's phone may be a Bhutan landline as well as a mobile (E1 review M3: a supplier never signs in and is
     * never sent an SMS). The mobile-only CHECK goes; one for either, stored +975 and the digits, takes its place.
     */
    public function up(): void
    {
        Schema::table('suppliers', function (Blueprint $table) {
            $table->dropCheckConstraint('phone_e164');
            $table->checkConstraint('phone_bhutan', "phone is null or phone ~ '".Phone::STORED_WITH_LANDLINE_PATTERN."'");
        });
    }

    public function down(): void
    {
        Schema::table('suppliers', function (Blueprint $table) {
            $table->dropCheckConstraint('phone_bhutan');
            $table->checkConstraint('phone_e164', "phone is null or phone ~ '".Phone::STORED_PATTERN."'");
        });
    }
};
