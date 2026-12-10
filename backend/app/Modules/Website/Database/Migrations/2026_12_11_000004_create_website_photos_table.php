<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * `website_photos` (Config, audited): a photo of the school's website (website plan W4): its private original in
     * `files` (never deleted, plan N6), the album or the event it belongs to (at most one; neither for a page box's
     * photo), alt text, caption, order, whether it is the album's or event's cover (one each), whether it should have
     * public copies (`public`, set while the item showing it is published) and when they were written (`public_at`,
     * set by WritePhotoRenditions; never while `public` is false), and the extension of the original and its copies.
     */
    public function up(): void
    {
        Schema::create('website_photos', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('file_id', 'files');
            $table->tenantForeign('album_id', 'website_albums', nullable: true);
            $table->tenantForeign('event_id', 'website_events', nullable: true);
            $table->text('alt');
            $table->text('caption')->nullable();
            $table->integer('position')->default(0);
            $table->boolean('is_cover')->default(false);
            $table->boolean('public')->default(false);
            $table->timestampTz('public_at')->nullable();
            $table->text('extension');

            $table->checkConstraint('one_owner', 'num_nonnulls(album_id, event_id) <= 1');
            $table->checkConstraint('written_only_while_public', 'public or public_at is null');
            $table->checkConstraint('extension_known', "extension in ('jpg', 'png', 'webp')");
            $table->checkConstraint('cover_has_owner', 'not is_cover or num_nonnulls(album_id, event_id) = 1');
            $table->uniqueWhere('website_photos_one_album_cover', ['school_id', 'album_id'], 'is_cover and album_id is not null');
            $table->uniqueWhere('website_photos_one_event_cover', ['school_id', 'event_id'], 'is_cover and event_id is not null');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('website_photos');
    }
};
