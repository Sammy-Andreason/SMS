<?php

declare(strict_types=1);

namespace App\Modules\People\Actions;

use App\Modules\People\Dzongkhag;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Gender;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\EnrolmentPlacement;
use App\Modules\People\Models\Student;
use App\Modules\People\Questionnaires\Definition;
use App\Modules\People\Questionnaires\Question;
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
use LogicException;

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
 *  - the admission form's fields (ARCHITECTURE 3.15), each text trimmed, blank means none: nationality, religion,
 *    home_language, previous_school, previous_grade, present_village, present_gewog, permanent_village,
 *    permanent_gewog (at most 255 characters); office_remarks (at most 2000); emis_code and application_no (at most
 *    255, each unique within the school); application_date (Y-m-d); present_dzongkhag and permanent_dzongkhag (a
 *    Dzongkhag value); passport_no (spaces kept, at most 32 characters, stored encrypted, never logged);
 *  - allergies: the admission form's allergy note, at most 2000 characters, blank means none. It is not a column:
 *    it is saved as the allergy answer of the current questionnaire definition (SaveQuestionnaire, in the same
 *    transaction, encrypted with the health answers), which keeps has_allergy_note in line. A blank note for a
 *    student without one writes nothing;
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

    /** The longest passport number stored. */
    public const int PASSPORT_MAX = 32;

    /** The longest office remark stored. */
    public const int REMARKS_MAX = 2000;

    public function __construct(
        private CurrentSchool $current,
        private IdentityBinder $binder,
        private SchoolClock $clock,
        private VoidEnrolment $voidEnrolment,
        private SaveQuestionnaire $saveQuestionnaire,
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
        $allergies = array_key_exists('allergies', $data)
            ? ['value' => FieldInput::text($data['allergies'], new FieldError('allergies', 'people.student.allergies_invalid'), Question::TEXT_MAX)]
            : null;

        try {
            return DB::transaction(function () use ($student, $attributes, $leftOn, $upcomingChoice, $allergies): Student {
                $student = $this->save($student, $attributes, $leftOn, $upcomingChoice);

                // A blank note for a student with none changes nothing: no questionnaire response is started for it.
                if ($allergies !== null && ($allergies['value'] !== null || $student->has_allergy_note)) {
                    $this->saveAllergies($student, $allergies['value']);
                }

                return $student;
            });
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
            'students_school_id_emis_code_unique' => new FieldError('emis_code', 'people.student.emis_code_taken'),
            'students_school_id_application_no_unique' => new FieldError('application_no', 'people.student.application_no_taken'),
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

        $emisCode = $attributes['emis_code'] ?? null;
        if (is_string($emisCode) && Student::query()->where('emis_code', $emisCode)->whereKeyNot($student->getKey())->exists()) {
            throw new FieldError('emis_code', 'people.student.emis_code_taken');
        }

        $applicationNo = $attributes['application_no'] ?? null;
        if (is_string($applicationNo) && Student::query()->where('application_no', $applicationNo)->whereKeyNot($student->getKey())->exists()) {
            throw new FieldError('application_no', 'people.student.application_no_taken');
        }

        if (array_key_exists('passport_no', $attributes) && $student->exists && $attributes['passport_no'] === $student->passport_no) {
            // Unchanged: keep the stored ciphertext rather than re-encrypt it.
            unset($attributes['passport_no']);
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

    /** The admission form's allergy note, as the current questionnaire's allergy answer. */
    private function saveAllergies(Student $student, ?string $allergies): void
    {
        $definition = Definition::current();
        [$section, $question] = $definition->allergyQuestion() ?? throw new LogicException("Questionnaire [{$definition->key()}] has no allergy question.");

        $this->saveQuestionnaire->handle($student, $definition->key(), [$section => [$question => $allergies]]);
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

        $texts = [
            'nationality' => new FieldError('nationality', 'people.student.nationality_invalid'),
            'religion' => new FieldError('religion', 'people.student.religion_invalid'),
            'home_language' => new FieldError('home_language', 'people.student.home_language_invalid'),
            'previous_school' => new FieldError('previous_school', 'people.student.previous_school_invalid'),
            'previous_grade' => new FieldError('previous_grade', 'people.student.previous_grade_invalid'),
            'emis_code' => new FieldError('emis_code', 'people.student.emis_code_invalid'),
            'application_no' => new FieldError('application_no', 'people.student.application_no_invalid'),
            'present_village' => new FieldError('present_village', 'people.student.village_invalid'),
            'present_gewog' => new FieldError('present_gewog', 'people.student.gewog_invalid'),
            'permanent_village' => new FieldError('permanent_village', 'people.student.village_invalid'),
            'permanent_gewog' => new FieldError('permanent_gewog', 'people.student.gewog_invalid'),
        ];
        foreach ($texts as $field => $invalid) {
            if (array_key_exists($field, $data)) {
                $attributes[$field] = FieldInput::text($data[$field], $invalid);
            }
        }

        if (array_key_exists('office_remarks', $data)) {
            $attributes['office_remarks'] = FieldInput::text($data['office_remarks'], new FieldError('office_remarks', 'people.student.office_remarks_invalid'), self::REMARKS_MAX);
        }

        if (array_key_exists('passport_no', $data)) {
            // Never echoed: the FieldError is built before the value is read.
            $attributes['passport_no'] = FieldInput::text($data['passport_no'], new FieldError('passport_no', 'people.student.passport_no_invalid'), self::PASSPORT_MAX);
        }

        if (array_key_exists('application_date', $data)) {
            $attributes['application_date'] = FieldInput::date($data['application_date'], new FieldError('application_date', 'people.student.application_date_invalid'));
        }

        $dzongkhags = [
            'present_dzongkhag' => new FieldError('present_dzongkhag', 'people.student.dzongkhag_invalid'),
            'permanent_dzongkhag' => new FieldError('permanent_dzongkhag', 'people.student.dzongkhag_invalid'),
        ];
        foreach ($dzongkhags as $field => $invalid) {
            if (array_key_exists($field, $data)) {
                $value = $data[$field];
                $attributes[$field] = $value === null || $value === '' ? null : FieldInput::enum($value, Dzongkhag::class, $invalid);
            }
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
