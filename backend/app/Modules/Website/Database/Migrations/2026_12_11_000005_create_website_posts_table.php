<?php

declare(strict_types=1);

use App\Modules\Website\PostKind;
use App\Modules\Website\PublishStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * `website_posts` (Config, audited): News & Updates (website plan W6): the kind, title and slug (unique in the
     * school), the date shown, a short summary, the article (its safe text source and the HTML made from it), an
     * optional cover photo, a vacancy's job type and apply-by date (null for every other kind), draft or published
     * (published_at set exactly when published).
     */
    public function up(): void
    {
        Schema::create('website_posts', function (Blueprint $table) {
            $table->tenant();
            $table->enum_check('kind', PostKind::class);
            $table->text('title');
            $table->text('slug');
            $table->date('shown_on');
            $table->text('summary');
            $table->text('body_source');
            $table->text('body_html');
            $table->tenantForeign('cover_photo_id', 'website_photos', nullable: true);
            $table->text('job_type')->nullable();
            $table->date('apply_by')->nullable();
            $table->enum_check('status', PublishStatus::class);
            $table->timestampTz('published_at')->nullable();

            $table->unique(['school_id', 'slug']);
            $table->checkConstraint('vacancy_fields', "kind = 'vacancy' or (job_type is null and apply_by is null)");
            $table->checkConstraint('published_when', "(status = 'published') = (published_at is not null)");
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('website_posts');
    }
};
