<?php

declare(strict_types=1);

use App\Platform\Database\DefinerFunctions;
use Illuminate\Database\Migrations\Migration;

/**
 * support_grants_active lists only active schools: an inactive school opens to nobody (SchoolAccess), so the owner
 * list must not offer "Open school" for it. sms_definer already reads schools(id, is_active).
 *
 * The function compares with the database's clock (now(), the transaction's start); SchoolAccess and the support
 * page use the application's. The two agree to within a request, and it is SchoolAccess that lets anyone in.
 */
return new class extends Migration
{
    public function up(): void
    {
        DefinerFunctions::create(
            'support_grants_active',
            '',
            'table (school_id uuid, expires_at timestamptz)',
            'select support_grants.school_id, max(support_grants.expires_at)
               from support_grants
               join schools on schools.id = support_grants.school_id
              where support_grants.revoked_at is null and support_grants.expires_at > now() and schools.is_active
              group by support_grants.school_id
              order by support_grants.school_id',
        );
    }

    public function down(): void
    {
        DefinerFunctions::create(
            'support_grants_active',
            '',
            'table (school_id uuid, expires_at timestamptz)',
            'select support_grants.school_id, max(support_grants.expires_at)
               from support_grants
              where support_grants.revoked_at is null and support_grants.expires_at > now()
              group by support_grants.school_id
              order by support_grants.school_id',
        );
    }
};
