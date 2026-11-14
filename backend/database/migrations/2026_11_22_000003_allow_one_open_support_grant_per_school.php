<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * At most one unrevoked support grant per school (fix I2). An expired grant that was never revoked counts as
     * open until the next grant stamps it (GrantSupport revokes every unrevoked grant before inserting), so two
     * first grants racing each other cannot both be inserted.
     */
    public function up(): void
    {
        Schema::table('support_grants', function (Blueprint $table) {
            $table->uniqueWhere('support_grants_one_open', ['school_id'], 'revoked_at is null');
        });
    }

    public function down(): void
    {
        Schema::table('support_grants', function (Blueprint $table) {
            $table->dropIndex('support_grants_one_open');
        });
    }
};
