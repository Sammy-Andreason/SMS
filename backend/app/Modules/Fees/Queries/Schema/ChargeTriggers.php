<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries\Schema;

use App\Platform\Database\BlueprintMacros;
use App\Platform\Database\Triggers;

/**
 * The charges' own triggers (design 3.3, 3.6), which only Fees needs, so they live here and not as Blueprint macros
 * (plan, Raw SQL). The fee_charges migration installs them through Platform\Database\Triggers.
 */
final class ChargeTriggers
{
    /** The trigger on fee_charges that ties a charge's student to its enrolment's. */
    public const string STUDENT_MATCHES = 'fee_charges_student_matches';

    /** The trigger on fee_plan_instalments that freezes a row a charge points at. */
    public const string INSTALMENT_USED = 'fee_plan_instalments_used';

    /**
     * Before a charge is inserted: its student is its enrolment's (design 3.6, "matching parents"). The enrolment is
     * read as the writer reads it (under RLS), with no lock of its own: an enrolment's student never changes (the
     * People enrolments_immutable trigger). The charge's foreign keys still take the student and the enrolment FOR
     * KEY SHARE at the insert, so every charge writer takes the student FOR KEY SHARE first (plan lock order, ruling
     * C5b I7), in People's student-then-enrolment order. One it cannot see is left to the foreign key and RLS.
     * (matchingParents compares a column the two parents share, and a student row has no student_id, so this is its
     * own trigger.)
     */
    public static function createStudentMatchesCheck(): void
    {
        $name = self::STUDENT_MATCHES;
        $raise = BlueprintMacros::raiseFor("{$name}: the student of a charge is its enrolment's", 'check_violation');

        Triggers::install('fee_charges', $name, 'before insert', "begin
                if exists (select 1 from enrolments e where e.id = new.enrolment_id and e.school_id = new.school_id and e.student_id is distinct from new.student_id) then
                    {$raise}
                end if;
                return new;
            end");
    }

    /**
     * Before a fee calendar row is updated or deleted: no charge points at it (design 3.3: an instalment a charge was
     * issued from never changes). The charges are read as the writer reads them (under RLS). SaveInstalment and
     * RecreateFeeCalendar refuse first, with their own message (Support\CalendarUse); GenerateDues holds the rows it
     * prices from FOR SHARE, so a row cannot move between its read and its charge.
     */
    public static function createInstalmentUsedCheck(): void
    {
        $name = self::INSTALMENT_USED;
        $raise = BlueprintMacros::raiseFor("{$name}: a fee calendar row a charge points at never changes", 'restrict_violation');

        Triggers::install('fee_plan_instalments', $name, 'before update or delete', "begin
                if exists (select 1 from fee_charges c where c.fee_plan_instalment_id = old.id and c.school_id = old.school_id) then
                    {$raise}
                end if;
                if tg_op = 'DELETE' then
                    return old;
                end if;
                return new;
            end");
    }
}
