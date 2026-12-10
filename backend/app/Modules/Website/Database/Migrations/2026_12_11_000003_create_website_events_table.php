<?php

declare(strict_types=1);

use App\Modules\Website\EventType;
use App\Modules\Website\PublishStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * `website_events` (Config, audited): the school's events (website plan W4, W7): title and slug (unique in the
     * school), the first day and the last (null: one day), the time (null: all day), place, type, a short note, the
     * write-up (its safe text source and the HTML made from it), draft or published (published_at set exactly when
     * published). W7 adds its screens; the table is made here so photos can point at it.
     */
    public function up(): void
    {
        Schema::create('website_events', function (Blueprint $table) {
            $table->tenant();
            $table->text('title');
            $table->text('slug');
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->time('starts_at')->nullable();
            $table->text('place')->nullable();
            $table->enum_check('type', EventType::class);
            $table->text('note')->nullable();
            $table->text('write_up_source')->nullable();
            $table->text('write_up_html')->nullable();
            $table->enum_check('status', PublishStatus::class);
            $table->timestampTz('published_at')->nullable();

            $table->unique(['school_id', 'slug']);
            $table->checkConstraint('days_in_order', 'ends_on is null or ends_on >= starts_on');
            $table->checkConstraint('published_when', "(status = 'published') = (published_at is not null)");
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('website_events');
    }
};
