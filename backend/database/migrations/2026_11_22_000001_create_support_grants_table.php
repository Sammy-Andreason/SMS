<?php

declare(strict_types=1);

use App\Platform\Database\DefinerFunctions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A school admin's time-limited permission for the platform owner to act in the school as support
     * (ARCHITECTURE 2.4, 11). Config, audited. Active while revoked_at is null and expires_at is in the future.
     * The owner panel reads which schools have one through support_grants_active (definer_lookup).
     */
    public function up(): void
    {
        Schema::create('support_grants', function (Blueprint $table) {
            $table->tenant();
            $table->foreignUuid('granted_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestampTz('expires_at');
            $table->timestampTz('revoked_at')->nullable();

            $table->index('granted_by_user_id');
            $table->index(['school_id', 'expires_at']);
        });

        DefinerFunctions::allowLookup('support_grants');
    }

    public function down(): void
    {
        Schema::dropIfExists('support_grants');
    }
};
