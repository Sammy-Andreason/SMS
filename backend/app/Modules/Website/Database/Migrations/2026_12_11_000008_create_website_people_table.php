<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * `website_people` (Config, audited): the people of Our People (website plan W10): their group, their name (null
     * while the school has not given it: the person is then hidden from the public, kept for staff to fill in), their
     * role, their photo (a website photo of its own, null for none) and their place in the group's order.
     */
    public function up(): void
    {
        Schema::create('website_people', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('group_id', 'website_people_groups');
            $table->text('name')->nullable();
            $table->text('role');
            $table->tenantForeign('photo_id', 'website_photos', nullable: true);
            $table->integer('position')->default(0);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('website_people');
    }
};
