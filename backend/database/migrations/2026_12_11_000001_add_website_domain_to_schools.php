<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The school's own domain, which serves its public website (website plan N1), set by the platform owner
     * (SetWebsiteDomain). Null until the domain is pointed. Unique, so a host names one school; lowercase, with no
     * scheme, port, path or leading www. (the CHECK repeats SetWebsiteDomain::PATTERN).
     */
    public function up(): void
    {
        Schema::table('schools', function (Blueprint $table) {
            $table->text('website_domain')->nullable()->unique();
            $table->checkConstraint(
                'website_domain_check',
                "website_domain ~ '^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$'",
            );
        });
    }

    public function down(): void
    {
        Schema::table('schools', function (Blueprint $table) {
            $table->dropCheckConstraint('website_domain_check');
            $table->dropUnique(['website_domain']);
            $table->dropColumn('website_domain');
        });
    }
};
