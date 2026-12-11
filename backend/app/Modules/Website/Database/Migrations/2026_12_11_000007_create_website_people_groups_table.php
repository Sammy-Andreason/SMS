<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * `website_people_groups` (Config, audited): the groups of Our People on the About page (website plan W10), such as
     * the board, the management team and the facilitators, each a name and its place in the page's order.
     */
    public function up(): void
    {
        Schema::create('website_people_groups', function (Blueprint $table) {
            $table->tenant();
            $table->text('name');
            $table->integer('position')->default(0);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('website_people_groups');
    }
};
