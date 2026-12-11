<?php

declare(strict_types=1);

use App\Modules\Website\PageKey;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * `website_pages` (Config, audited): each page's text as boxes (website plan W9, Pages\PageSchema), one row per
     * page of the school: what the site shows (`published`, blank until first published), the draft staff are
     * editing (null when none), and when it was last published (null: never).
     */
    public function up(): void
    {
        Schema::create('website_pages', function (Blueprint $table) {
            $table->tenant();
            $table->enum_check('key', PageKey::class);
            $table->jsonb('published');
            $table->jsonb('draft')->nullable();
            $table->timestampTz('published_at')->nullable();

            $table->unique(['school_id', 'key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('website_pages');
    }
};
