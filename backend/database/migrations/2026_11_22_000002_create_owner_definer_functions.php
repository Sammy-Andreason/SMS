<?php

declare(strict_types=1);

use App\Platform\Database\DefinerFunctions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The owner panel's two cross-school reads (ARCHITECTURE 2.4, paths 3 and 5), called only from Platform\Owner
 * (OwnerUsage, SupportGrantsActive). Both return counts or times per school, never a name or a record.
 *
 * owner_usage_counts: per school, its active students, its staff not archived, and the distinct users bound to it
 * who signed in during the last 30 days. sms_definer gains users(id, last_login_at) for that, and nothing else of
 * users; it already reads schools(id, is_active).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('grant select (id, last_login_at) on table public.users to sms_definer');

        DefinerFunctions::create(
            'owner_usage_counts',
            '',
            'table (school_id uuid, students bigint, staff bigint, active_users bigint)',
            "select schools.id,
                    (select count(*) from students where students.school_id = schools.id and students.status = 'active'),
                    (select count(*) from staff where staff.school_id = schools.id and staff.archived_at is null),
                    (select count(distinct school_logins.user_id)
                       from school_logins
                       join users on users.id = school_logins.user_id
                      where school_logins.school_id = schools.id
                        and users.last_login_at > now() - interval '30 days')
               from schools
              order by schools.id",
        );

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

    public function down(): void
    {
        DefinerFunctions::drop('support_grants_active');
        DefinerFunctions::drop('owner_usage_counts');
        DB::statement('revoke select (id, last_login_at) on table public.users from sms_definer');
    }
};
