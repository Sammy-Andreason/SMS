<?php

declare(strict_types=1);

use App\Platform\Database\DefinerFunctions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * owner_usage_counts gains sms_sent (fees design A8): the school's SMS metered this month, in the school's own month
 * (sms_usage_monthly is kept by local month). Still counts only, still one of the five definer functions.
 *
 * sms_definer may now read sms_usage_monthly (a definer_lookup policy) and schools.timezone, the one more schools
 * column it needs to know which month is "this month" for each school; nothing else of schools.
 */
return new class extends Migration
{
    private const string BEFORE = "select schools.id,
                    (select count(*) from students where students.school_id = schools.id and students.status = 'active'),
                    (select count(*) from staff where staff.school_id = schools.id and staff.archived_at is null),
                    (select count(distinct school_logins.user_id)
                       from school_logins
                       join users on users.id = school_logins.user_id
                      where school_logins.school_id = schools.id
                        and users.last_login_at > now() - interval '30 days')
               from schools
              order by schools.id";

    public function up(): void
    {
        DB::statement('grant select (timezone) on table public.schools to sms_definer');
        DefinerFunctions::allowLookup('sms_usage_monthly');

        DefinerFunctions::create(
            'owner_usage_counts',
            '',
            'table (school_id uuid, students bigint, staff bigint, active_users bigint, sms_sent bigint)',
            "select schools.id,
                    (select count(*) from students where students.school_id = schools.id and students.status = 'active'),
                    (select count(*) from staff where staff.school_id = schools.id and staff.archived_at is null),
                    (select count(distinct school_logins.user_id)
                       from school_logins
                       join users on users.id = school_logins.user_id
                      where school_logins.school_id = schools.id
                        and users.last_login_at > now() - interval '30 days'),
                    coalesce((select sum(sms_usage_monthly.count) from sms_usage_monthly
                               where sms_usage_monthly.school_id = schools.id
                                 and sms_usage_monthly.month = date_trunc('month', now() at time zone schools.timezone)::date), 0)::bigint
               from schools
              order by schools.id",
        );
    }

    public function down(): void
    {
        DefinerFunctions::create('owner_usage_counts', '', 'table (school_id uuid, students bigint, staff bigint, active_users bigint)', self::BEFORE);
        DefinerFunctions::disallowLookup('sms_usage_monthly');
        DB::statement('revoke select (timezone) on table public.schools from sms_definer');
    }
};
