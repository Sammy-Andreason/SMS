<?php

declare(strict_types=1);

namespace App\Modules\People\Actions;

use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Gender;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\EnrolmentPlacement;
use App\Modules\People\Models\Student;
use App\Modules\People\StudentStatus;
use App\Modules\People\Support\CidHasher;
use App\Modules\People\UpcomingEnrolmentChoice;
use App\Modules\School\AcademicYearStatus;
use App\Platform\Database\Violation;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Identity\IdentityBinder;
use App\Platform\Identity\SubjectKind;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Creates or updates a student of the current school in one transaction, and brings their login bindings in
 * line (ReconcilesLogins on save, and IdentityBinder::contactChanged, as SaveStaff does): a contact, login_enabled
 * or status change can add or remove the student's binding; leaving removes it.
 *
 * Keys of $data, each optional on update (an absent key leaves the value as it is):
 *  - first_name, last_name, admission_no: required on create, never blank, at most 255 characters; admission_no
 *    unique within the school;
 *  - email, phone: normalised as for staff; blank means none;
 *  - date_of_birth: Y-m-d or blank; gender: male|female|other or blank;
 *  - cid: free text (owner decision O10: a Bhutanese CID, a passport or a permit number alike), spaces ignored,
 *    at most 32 characters; blank means none; stored encrypted with a blind index, unique within the school;
 *  - login_enabled: true only while the student has an email or a phone (PRD 6.2);
 *  - status: active|left;
 *  - left_on: Y-m-d or blank, the leaving date. A value that is not a date is refused on any save; the date is
 *    used only by a save that changes the status to left, where blank or absent means the school's today.
 *  - upcoming_enrolment: close|void, read only when a save that changes the status to left finds the student
 *    enrolled (and not void) in a year that is still upcoming; then it is required (owner decision O13).
 *
 * Leaving (owner decision O7): when the status becomes left, the same transaction closes the student's active
 * enrolment in the school's current year (status left, left_on) and ends its open placement on that date. The
 * date may not be before the enrolment's joined_on or the open placement's start (FieldError on left_on). An
 * enrolment in a year that is still upcoming (enrolled or promoted ahead of the year switch) is closed or voided
 * as upcoming_enrolment says (owner decision O13): close sets it left with left_on the later of the leaving date
 * and the year's first day (and no earlier than it was joined or placed), ending its open placement then; void is
 * VoidEnrolment on the leaving date. Without a choice the save is refused (FieldError on upcoming_enrolment);
 * with no such enrolment the key is ignored. Making a left student active again reopens nothing: that is
 * ReadmitStudent (owner decision O14).
 *
 * Every refusal is a FieldError naming the field, thrown before anything is written. None carries the CID.
 */
final readonly class SaveStudent
{
    /** The longest CID stored, counted after spaces are removed. */
    public const int CID_MAX = 32;

    public function __construct(
        private CurrentSchool $current,
        private IdentityBinder $binder,
        private SchoolClock $clock,
        private VoidEnrolment $voidEnrolment,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(array $data, ?Student $student = null): Student
    {
        $this->current->require();

        $student ??= new Student;
        $attributes = self::attributes($data, $student->exists);
        $leftOn = FieldInput::date($data['left_on'] ?? null, new FieldError('left_on', 'people.student.left_on_invalid'));
        $upcomingChoice = $data['upcoming_enrolment'] ?? null;

        try {
            return DB::transaction(fn (): Student => $this->save($student, $attributes, $leftOn, $upcomingChoice));
        } catch (UniqueConstraintViolationException $e) {
            // Another save took the number or the CID between this one's check and its write; the transaction has
            // rolled back. Answer as the check would have.
            throw self::fieldErrorFor(Violation::constraint($e)) ?? $e;
        }
    }

    /**
     * The field a unique index of students speaks for. Decided on the index the database named: the statement's
     * text lists cid_hash on every insert that sets a CID, whichever index refused it.
     */
    public static function fieldErrorFor(?string $constraint): ?FieldError
    {
        return match ($constraint) {
            'students_school_id_cid_hash_unique' => new FieldError('cid', 'people.student.cid_taken'),
            'students_school_id_admission_no_unique' => new FieldError('admission_no', 'people.student.admission_no_taken'),
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function save(Student $student, array $attributes, ?string $leftOn, mixed $upcomingChoice): Student
    {
        $admissionNo = $attributes['admission_no'] ?? null;
        if (is_string($admissionNo) && Student::query()->where('admission_no', $admissionNo)->whereKeyNot($student->getKey())->exists()) {
            throw new FieldError('admission_no', 'people.student.admission_no_taken');
        }

        if (array_key_exists('cid', $attributes)) {
            $cid = $attributes['cid'];
            $hash = is_string($cid) ? CidHasher::hash($cid) : null;

            if ($hash !== null && $hash === $student->cid_hash) {
                // Unchanged: keep the stored ciphertext rather than re-encrypt (which would audit a change).
                unset($attributes['cid']);
            } elseif ($hash !== null && Student::query()->where('cid_hash', $hash)->whereKeyNot($student->getKey())->exists()) {
                throw new FieldError('cid', 'people.student.cid_taken');
            }
        }

        $email = array_key_exists('email', $attributes) ? $attributes['email'] : $student->email;
        $phone = array_key_exists('phone', $attributes) ? $attributes['phone'] : $student->phone;
        $loginEnabled = array_key_exists('login_enabled', $attributes) ? $attributes['login_enabled'] : $student->login_enabled;

        if ($loginEnabled === true && $email === null && $phone === null) {
            throw new FieldError('login_enabled', 'people.student.login_needs_contact');
        }

        // Checked and locked before the student is touched, so a refused leaving date changes nothing.
        $leaving = $student->exists && ($attributes['status'] ?? null) === StudentStatus::Left && $student->status !== StudentStatus::Left;
        $leavingOn = $leftOn ?? $this->clock->today()->toDateString();
        $closing = $leaving ? $this->enrolmentToClose($student, $leavingOn) : null;
        [$choice, $upcoming] = $leaving ? $this->upcomingEnrolments($student, $upcomingChoice) : [null, []];

        $student->fill($attributes)->save();

        if ($closing !== null) {
            [$enrolment, $placements, $on] = $closing;
            self::close($enrolment, $placements, $on);
        }

        foreach ($upcoming as [$enrolment, $placements, $earliest]) {
            if ($choice === UpcomingEnrolmentChoice::Void) {
                $this->voidEnrolment->handle($enrolment, CarbonImmutable::parse($leavingOn));
            } else {
                self::close($enrolment, $placements, max($leavingOn, $earliest));
            }
        }

        $this->binder->contactChanged(SubjectKind::Student, $student->id, null, null, $student->email, $student->phone);

        return $student;
    }

    /**
     * Ends the placements on $on and closes the enrolment as left on that day.
     *
     * @param  list<EnrolmentPlacement>  $placements
     */
    private static function close(Enrolment $enrolment, array $placements, string $on): void
    {
        foreach ($placements as $placement) {
            $placement->fill(['ends_on' => $on])->save();
        }

        $enrolment->fill(['status' => EnrolmentStatus::Left, 'left_on' => $on])->save();
    }

    /**
     * The leaving student's active enrolments in years still upcoming, locked, each with its open placements and
     * the earliest day it can be closed on (its year's first day, and no earlier than it was joined or placed),
     * and what the caller chose to do with them. No enrolment, no choice needed: the key is then ignored.
     *
     * @return array{0: UpcomingEnrolmentChoice|null, 1: list<array{0: Enrolment, 1: list<EnrolmentPlacement>, 2: string}>}
     */
    private function upcomingEnrolments(Student $student, mixed $choice): array
    {
        $enrolments = Enrolment::query()
            ->where('student_id', $student->id)
            ->where('status', EnrolmentStatus::Active)
            ->whereHas('academicYear', fn (Builder $year) => $year->where('status', AcademicYearStatus::Upcoming))
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($enrolments->isEmpty()) {
            return [null, []];
        }

        if ($choice === null || $choice === '') {
            throw new FieldError('upcoming_enrolment', 'people.student.upcoming_enrolment_required');
        }

        $choice = FieldInput::enum($choice, UpcomingEnrolmentChoice::class, new FieldError('upcoming_enrolment', 'people.student.upcoming_enrolment_invalid'));

        $upcoming = [];
        foreach ($enrolments as $enrolment) {
            $open = array_values(EnrolmentPlacement::query()->where('enrolment_id', $enrolment->id)->whereNull('ends_on')->lockForUpdate()->get()->all());
            $earliest = max($enrolment->academicYear->starts_on->toDateString(), $enrolment->joined_on->toDateString());

            foreach ($open as $placement) {
                $earliest = max($earliest, $placement->starts_on->toDateString());
            }

            $upcoming[] = [$enrolment, $open, $earliest];
        }

        return [$choice, $upcoming];
    }

    /**
     * The leaving student's active enrolment in the current year, locked, with its open placements and the
     * date to close them on; null when there is none. Enrolment first, then placements: PromoteYear's order.
     *
     * @return array{0: Enrolment, 1: list<EnrolmentPlacement>, 2: string}|null
     */
    private function enrolmentToClose(Student $student, string $on): ?array
    {
        $enrolment = Enrolment::query()
            ->where('student_id', $student->id)
            ->where('status', EnrolmentStatus::Active)
            ->whereHas('academicYear', fn (Builder $year) => $year->where('status', AcademicYearStatus::Current))
            ->lockForUpdate()
            ->first();

        if ($enrolment === null) {
            return null;
        }

        $open = array_values(EnrolmentPlacement::query()->where('enrolment_id', $enrolment->id)->whereNull('ends_on')->lockForUpdate()->get()->all());

        $earliest = $enrolment->joined_on->toDateString();
        foreach ($open as $placement) {
            $earliest = max($earliest, $placement->starts_on->toDateString());
        }

        if ($on < $earliest) {
            throw new FieldError('left_on', 'people.student.left_on_too_early');
        }

        return [$enrolment, $open, $on];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function attributes(array $data, bool $exists): array
    {
        $attributes = [];

        $required = [
            'first_name' => new FieldError('first_name', 'people.student.first_name_required'),
            'last_name' => new FieldError('last_name', 'people.student.last_name_required'),
            'admission_no' => new FieldError('admission_no', 'people.student.admission_no_required'),
        ];
        foreach ($required as $field => $missing) {
            if (array_key_exists($field, $data) || ! $exists) {
                $attributes[$field] = FieldInput::text($data[$field] ?? null, $missing) ?? throw $missing;
            }
        }

        if (array_key_exists('email', $data)) {
            $attributes['email'] = FieldInput::email($data['email'], new FieldError('email', 'people.student.email_invalid'));
        }

        if (array_key_exists('phone', $data)) {
            $attributes['phone'] = FieldInput::phone($data['phone'], new FieldError('phone', 'people.student.phone_invalid'));
        }

        if (array_key_exists('date_of_birth', $data)) {
            $attributes['date_of_birth'] = FieldInput::date($data['date_of_birth'], new FieldError('date_of_birth', 'people.student.date_of_birth_invalid'));
        }

        if (array_key_exists('gender', $data)) {
            $gender = $data['gender'];
            $attributes['gender'] = $gender === null || $gender === ''
                ? null
                : FieldInput::enum($gender, Gender::class, new FieldError('gender', 'people.student.gender_invalid'));
        }

        if (array_key_exists('cid', $data)) {
            // Free text. The FieldError is built before the value is read and never carries it.
            $invalid = new FieldError('cid', 'people.student.cid_invalid');
            $cid = FieldInput::text($data['cid'], $invalid);
            $cid = $cid === null ? '' : CidHasher::normalize($cid);

            if (mb_strlen($cid) > self::CID_MAX) {
                throw $invalid;
            }

            $attributes['cid'] = $cid === '' ? null : $cid;
        }

        if (array_key_exists('login_enabled', $data)) {
            $attributes['login_enabled'] = FieldInput::bool($data['login_enabled'], new FieldError('login_enabled', 'people.student.login_enabled_invalid'));
        }

        if (array_key_exists('status', $data)) {
            $attributes['status'] = FieldInput::enum($data['status'], StudentStatus::class, new FieldError('status', 'people.student.status_invalid'));
        }

        return $attributes;
    }
}
