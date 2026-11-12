<?php

declare(strict_types=1);

use App\Platform\Database\DefinerFunctions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The three identity lookups (ARCHITECTURE 2.4, path 2). Called only through Platform\Identity\ContactDirectory.
 * Matching is plain equality on stored, normalised values (lowercase email, E.164 phone), so the
 * contact indexes serve it. A login-enabled record is: staff not archived, any guardian, and a
 * student with login_enabled and status active.
 */
return new class extends Migration
{
    private const string MATCHES = "
        select staff.school_id, 'staff'::text as subject_kind, staff.id as subject_id
          from staff
         where staff.archived_at is null
           and ((p_type = 'email' and staff.email = p_value) or (p_type = 'phone' and staff.phone = p_value))
        union all
        select guardians.school_id, 'guardian'::text, guardians.id
          from guardians
         where (p_type = 'email' and guardians.email = p_value) or (p_type = 'phone' and guardians.phone = p_value)
        union all
        select students.school_id, 'student'::text, students.id
          from students
         where students.login_enabled and students.status = 'active'
           and ((p_type = 'email' and students.email = p_value) or (p_type = 'phone' and students.phone = p_value))";

    public function up(): void
    {
        // identity_schools_for_user joins the global schools table: it reads two columns and nothing else.
        DB::statement('grant select (id, is_active) on table public.schools to sms_definer');

        DefinerFunctions::create(
            'identity_contact_known',
            'p_type text, p_value text',
            'boolean',
            'select exists ('.self::MATCHES.')',
        );

        DefinerFunctions::create(
            'identity_matches_for_contact',
            'p_type text, p_value text',
            'table (school_id uuid, subject_kind text, subject_id uuid)',
            'select m.school_id, m.subject_kind, m.subject_id from ('.self::MATCHES.') as m order by m.school_id, m.subject_kind, m.subject_id',
        );

        DefinerFunctions::create(
            'identity_schools_for_user',
            'p_user_id uuid',
            'table (school_id uuid, subject_kind text)',
            'select distinct school_logins.school_id, school_logins.subject_kind
               from school_logins
               join schools on schools.id = school_logins.school_id
              where school_logins.user_id = p_user_id and schools.is_active
              order by school_logins.school_id, school_logins.subject_kind',
        );
    }

    public function down(): void
    {
        DefinerFunctions::drop('identity_schools_for_user', 'p_user_id uuid');
        DefinerFunctions::drop('identity_matches_for_contact', 'p_type text, p_value text');
        DefinerFunctions::drop('identity_contact_known', 'p_type text, p_value text');
        DB::statement('revoke select (id, is_active) on table public.schools from sms_definer');
    }
};
