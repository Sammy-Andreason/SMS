<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Owner decision D30: someone restored a year or more after they were archived starts from zero carried leave
     * (Leave\Listeners\LapseLeaveOnReturn). What their last leave year held lapses then, as a lapse tied to neither an
     * opening nor a request: negative, and with its note saying why.
     */
    public function up(): void
    {
        Schema::table('leave_ledger', function (Blueprint $table) {
            $table->dropCheckConstraint('lapse');
            $table->checkConstraint('lapse', "kind <> 'lapse' or ((opening_id is null) <> (leave_request_id is null) and (days < 0 or (opening_id is not null and note is not null))) or (opening_id is null and leave_request_id is null and days < 0 and note is not null)");
        });
    }

    /**
     * Forward only once used (review M4): the old constraints refuse the lines this one allows, so down() fails while
     * any such line is in the ledger, which is insert-only.
     */
    public function down(): void
    {
        Schema::table('leave_ledger', function (Blueprint $table) {
            $table->dropCheckConstraint('lapse');
            $table->checkConstraint('lapse', "kind <> 'lapse' or ((opening_id is null) <> (leave_request_id is null) and (days < 0 or (opening_id is not null and note is not null)))");
        });
    }
};
