<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * `website_albums` (Config, audited): the gallery's albums (website plan W4, W8), each a name unique in the school
     * and its place in the gallery's order. W8 adds its screens; the table is made here so photos can point at it.
     */
    public function up(): void
    {
        Schema::create('website_albums', function (Blueprint $table) {
            $table->tenant();
            $table->text('name');
            $table->integer('position')->default(0);

            $table->unique(['school_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('website_albums');
    }
};
