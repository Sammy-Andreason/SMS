<?php

declare(strict_types=1);

use App\Platform\Reporting\ReportFormat;
use App\Platform\Reporting\ReportStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A heavy export, queued (fees design 8.2; ARCHITECTURE 8.5): which report, with which params and in which
     * format, who asked, and once RunReportJob has run it, the stored file or the error. A Fact: frozen once written
     * but for its status (moved by RunReport) and the file, the time it finished and the error, each set once.
     */
    public function up(): void
    {
        Schema::create('report_runs', function (Blueprint $table) {
            $table->tenant();
            $table->text('report_key');
            $table->jsonb('params')->default('{}');
            $table->enum_check('format', ReportFormat::class);
            $table->enum_check('status', ReportStatus::class)->default(ReportStatus::Queued->value);
            $table->tenantForeign('file_id', 'files', nullable: true);
            $table->foreignUuid('requested_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestampTz('finished_at')->nullable();
            $table->text('error')->nullable();

            // The FK to the global users table needs an index (check 6); it cannot lead with school_id.
            $table->index('requested_by_user_id');
            $table->freezeRows(settableOnce: ['file_id', 'finished_at', 'error'], changeable: ['status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('report_runs');
    }
};
