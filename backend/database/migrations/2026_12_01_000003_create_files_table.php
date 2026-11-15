<?php

declare(strict_types=1);

use App\Platform\Files\FileRetention;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Every school's stored files (ARCHITECTURE 8.1): one row per object on the disk, written by FileStore. A Fact,
     * insert-only: the app role may read and add rows, never change or remove them (A5's insertOnly() macro later
     * gives the same guarantee to every fact table; until then the grant is revoked here). Owners point at a file
     * with their own column (`receipt_file_id`), never polymorphically.
     */
    public function up(): void
    {
        Schema::create('files', function (Blueprint $table) {
            $table->tenant();
            $table->text('disk');
            $table->text('path');
            $table->text('mime');
            $table->bigInteger('size_bytes');
            $table->char('sha256', 64);
            $table->text('original_name');
            $table->foreignUuid('uploaded_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->enum_check('retention', FileRetention::class)->default(FileRetention::Keep->value);
            $table->timestampTz('scanned_at')->nullable();

            $table->unique(['school_id', 'path']);
            // The FK to the global users table needs an index (check 6); it cannot lead with school_id.
            $table->index('uploaded_by_user_id');
            $table->checkConstraint('size_bytes_check', 'size_bytes >= 0');
        });

        DB::statement('revoke update, delete, truncate on files from sms_app');
    }

    public function down(): void
    {
        Schema::dropIfExists('files');
    }
};
