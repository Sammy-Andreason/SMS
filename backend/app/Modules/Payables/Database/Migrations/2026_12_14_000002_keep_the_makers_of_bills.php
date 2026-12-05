<?php

declare(strict_types=1);

use App\Modules\Payables\Queries\Schema\BillTriggers;
use App\Platform\Database\Triggers;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Every maker of a bill (E2a fix round 1, the ruling on makers; as journal drafts): its author
     * (`created_by_user_id`), its last editor (`updated_by_user_id`) and every user who ever saved it
     * (`editor_user_ids`, grow-only and fixed once it is submitted: BillTriggers::editorsGuard). Bill::makers() reads
     * them with its submitter; none of them decides it. Nullable: bills saved before this have none known, and keep
     * their submitter as their maker.
     *
     * A bill waiting for the principal keeps what it says (BillTriggers::submittedHeld, review m10).
     */
    public function up(): void
    {
        Schema::table('bills', function (Blueprint $table) {
            $table->foreignUuid('created_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignUuid('updated_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->jsonb('editor_user_ids')->default('[]');
            // The FKs to the global users table need an index each (check 6); they cannot lead with school_id.
            $table->index('created_by_user_id');
            $table->index('updated_by_user_id');
        });

        BillTriggers::editorsGuard();
        BillTriggers::submittedHeld();
    }

    public function down(): void
    {
        Triggers::drop('bills', BillTriggers::SUBMITTED);
        Triggers::drop('bills', BillTriggers::EDITORS);
        Schema::table('bills', function (Blueprint $table) {
            $table->dropColumn('editor_user_ids');
            $table->dropConstrainedForeignId('updated_by_user_id');
            $table->dropConstrainedForeignId('created_by_user_id');
        });
    }
};
