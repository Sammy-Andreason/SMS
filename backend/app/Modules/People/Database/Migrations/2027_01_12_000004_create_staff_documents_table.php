<?php

declare(strict_types=1);

use App\Modules\People\StaffDocumentKind;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Fact, voidable. A staff member's document (Stage 2 part 2, P4): its kind, a title, the stored file (FileStore)
     * and an optional expiry, with who uploaded it (created_at is when). Never deleted: a void sets the three void
     * columns once and together, and a voided document leaves the staff page but keeps its row and its file (T12).
     * Frozen once written but for the void. Written only by AddStaffDocument and VoidStaffDocument.
     */
    public function up(): void
    {
        Schema::create('staff_documents', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('staff_id', 'staff');
            $table->enum_check('kind', StaffDocumentKind::class);
            $table->text('title');
            $table->tenantForeign('file_id', 'files');
            $table->date('expires_on')->nullable();
            $table->foreignUuid('uploaded_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestampTz('voided_at')->nullable();
            $table->foreignUuid('voided_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('void_reason')->nullable();
            // The FKs to the global users table need an index each; they cannot lead with school_id.
            $table->index('uploaded_by_user_id');
            $table->index('voided_by_user_id');

            $table->checkConstraint('title_given', "btrim(title) <> ''");
            $table->checkConstraint('void_complete', '(voided_at is null) = (voided_by_user_id is null) and (voided_at is null) = (void_reason is null)');

            $table->freezeRows(settableOnce: ['voided_at', 'voided_by_user_id', 'void_reason']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_documents');
    }
};
