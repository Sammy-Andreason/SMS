<?php

declare(strict_types=1);

use App\Platform\Database\DefinerFunctions;
use Illuminate\Database\Migrations\Migration;

/**
 * Owner decision 2026-11-13 (ARCHITECTURE 3.12): no login code is sent to a contact known only at inactive
 * schools, so identity_contact_known now requires the record's school to be active. identity_matches_for_contact
 * is left as it was: a verify still binds records of an inactive school, and reactivating it restores access.
 * sms_definer already reads schools(id, is_active).
 */
return new class extends Migration
{
    /** The login-eligible records carrying the contact (the rule of the functions' first migration). */
    private const string MATCHES = "
        select staff.school_id
          from staff
         where staff.archived_at is null
           and ((p_type = 'email' and staff.email = p_value) or (p_type = 'phone' and staff.phone = p_value))
        union all
        select guardians.school_id
          from guardians
         where (p_type = 'email' and guardians.email = p_value) or (p_type = 'phone' and guardians.phone = p_value)
        union all
        select students.school_id
          from students
         where students.login_enabled and students.status = 'active'
           and ((p_type = 'email' and students.email = p_value) or (p_type = 'phone' and students.phone = p_value))";

    public function up(): void
    {
        DefinerFunctions::create(
            'identity_contact_known',
            'p_type text, p_value text',
            'boolean',
            'select exists (select 1 from ('.self::MATCHES.') as m join schools on schools.id = m.school_id where schools.is_active)',
        );
    }

    public function down(): void
    {
        DefinerFunctions::create(
            'identity_contact_known',
            'p_type text, p_value text',
            'boolean',
            'select exists ('.self::MATCHES.')',
        );
    }
};
