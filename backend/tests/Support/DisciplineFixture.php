<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\EnrolmentPlacement;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\GuardianStudent;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffRole;
use App\Modules\People\Models\Student;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClass;
use App\Modules\School\Models\Section;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Identifier;
use App\Platform\Identity\IdentityBinder;
use App\Platform\Identity\Models\User;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * The discipline tests' school (Task C1): Monday 9 November 2026, 10:00 in Thimphu, in the 2026 year.
 *
 *  - V A, class facilitator Dawa (dawa@example.com): Karma Wangmo (karma@example.com, may sign in), whose parents are
 *    Pema (pema@example.com, primary) and Dorji (dorji@example.com).
 *  - V B, class facilitator Sonam (sonam@example.com): Tashi Dorji, whose parent is Kinley (kinley@example.com).
 *  - Ugyen (ugyen@example.com) is the principal; Choki (choki@example.com) is a second principal.
 */
final readonly class DisciplineFixture
{
    /** Monday 9 November 2026, 10:00 in Thimphu (UTC+6). The school day before it is Friday 6 November. */
    public const string MONDAY = '2026-11-09 04:00:00';

    public function __construct(
        public School $school,
        public string $sectionA,
        public string $sectionB,
        public string $karma,
        public string $tashi,
        public string $dawa,
        public string $sonam,
        public string $ugyen,
        public string $choki,
        public string $pema,
        public string $dorji,
        public string $kinley,
    ) {}

    public static function make(School $school): self
    {
        Carbon::setTestNow(self::MONDAY);

        return app(CurrentSchool::class)->run($school, function () use ($school): self {
            $year = AcademicYear::factory()->current()->create(['name' => '2026', 'starts_on' => '2026-03-01', 'ends_on' => '2026-12-15']);
            $five = SchoolClass::factory()->create(['name' => 'V', 'position' => 7]);

            $dawa = self::staff('Dawa Lhamo', 'dawa@example.com', Role::Facilitator);
            $sonam = self::staff('Sonam Choden', 'sonam@example.com', Role::Facilitator);
            $ugyen = self::staff('Ugyen Tshering', 'ugyen@example.com', Role::Principal);
            $choki = self::staff('Choki Dema', 'choki@example.com', Role::Principal);

            $sectionA = self::section($year, $five, 'A', $dawa);
            $sectionB = self::section($year, $five, 'B', $sonam);

            $karma = Student::factory()->create(['first_name' => 'Karma', 'last_name' => 'Wangmo', 'email' => 'karma@example.com', 'login_enabled' => true]);
            self::enrol($sectionA, $karma);
            $tashi = Student::factory()->create(['first_name' => 'Tashi', 'last_name' => 'Dorji']);
            self::enrol($sectionB, $tashi);

            $pema = self::guardian('Pema Wangmo', 'pema@example.com', $karma, true);
            $dorji = self::guardian('Dorji Wangchuk', 'dorji@example.com', $karma, false);
            $kinley = self::guardian('Kinley Dorji', 'kinley@example.com', $tashi, true);

            return new self(
                $school, $sectionA->id, $sectionB->id, $karma->id, $tashi->id, $dawa->id, $sonam->id, $ugyen->id, $choki->id,
                $pema->id, $dorji->id, $kinley->id,
            );
        });
    }

    /** The user who proved $email, bound to this school's records carrying it. Call outside any school. */
    public function user(string $email): User
    {
        return app(IdentityBinder::class)->onVerified(Identifier::parse($email) ?? throw new LogicException("Not an email: {$email}"));
    }

    /** Signs in, for the Actions, the person with $email (ActsInSchool::signedIn). Leave with ActsInSchool::none(). */
    public function actAs(string $email): User
    {
        app(CurrentSchool::class)->clear();
        $user = $this->user($email);
        ActsInSchool::signedIn($this->school, $user);

        return $user;
    }

    /**
     * A note's fields for AddNote, with $overrides.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function input(array $overrides = []): array
    {
        return [
            'day' => '2026-11-09',
            'category' => 'homework',
            'what_happened' => 'Did not bring the maths homework again.',
            'action_taken' => 'spoken_to',
            'severity' => 'minor',
            ...$overrides,
        ];
    }

    private static function staff(string $name, string $email, Role $role): Staff
    {
        $staff = Staff::factory()->create(['name' => $name, 'email' => $email]);
        StaffRole::factory()->create(['staff_id' => $staff->id, 'role' => $role]);

        return $staff;
    }

    private static function section(AcademicYear $year, SchoolClass $class, string $name, Staff $facilitator): Section
    {
        return Section::factory()->create([
            'academic_year_id' => $year->id, 'class_id' => $class->id, 'name' => $name, 'class_facilitator_staff_id' => $facilitator->id,
        ]);
    }

    private static function enrol(Section $section, Student $student): void
    {
        $enrolment = Enrolment::factory()->create([
            'student_id' => $student->id, 'academic_year_id' => $section->academic_year_id, 'class_id' => $section->class_id,
            'status' => EnrolmentStatus::Active,
        ]);
        EnrolmentPlacement::factory()->create(['enrolment_id' => $enrolment->id, 'section_id' => $section->id]);
    }

    private static function guardian(string $name, string $email, Student $child, bool $primary): Guardian
    {
        $guardian = Guardian::factory()->create(['name' => $name, 'email' => $email]);
        GuardianStudent::factory()->create(['guardian_id' => $guardian->id, 'student_id' => $child->id, 'is_primary' => $primary]);

        return $guardian;
    }
}
