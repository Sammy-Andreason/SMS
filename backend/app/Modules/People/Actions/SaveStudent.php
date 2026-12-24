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
use App\Modules\People\StudentStatus;
use App\Modules\People\Support\CidHasher;
use App\Modules\People\UpcomingEnrolmentChoice;
use App\Modules\School\AcademicYearStatus;
use App\Platform\Database\Transactions;
use App\Platform\Database\Violation;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Identity\IdentityBinder;
use App\Platform\Identity\SmsSwitch;
use App\Platform\Identity\SubjectKind;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use LogicException;

/**
 * Creates or updates a student of the current school in one transaction, and brings their login bindings in
 * line (ReconcilesLogins on save, and IdentityBinder::contactChanged, as SaveStaff does): a contact, login_enabled
 * or status change can add or remove the student's binding; leaving removes it.
 *
 * Keys of $data are the fillable columns of Student (each optional on update; an absent key leaves the value as
 * it is, blank means none) plus left_on, upcoming_enrolment and allergies. first_name, last_name and admission_no
 * are required on create; admission_no, emis_code, application_no and the CID are unique within the school. The
 * CID is free text (owner decision O10, CidHasher::parse); it and the passport number are stored encrypted and
 * never logged. login_enabled needs an email, or a phone where SMS is on (PRD 6.2). left_on is the leaving date (blank or absent:
 * the school's today), upcoming_enrolment is close|void (owner decision O13, below). allergies is the admission
 * form's allergy note: not a column, it is saved as the current questionnaire's allergy answer
 * (SaveQuestionnaire, same transaction), which keeps has_allergy_note in line.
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
 * A leaving day after the school's today is recorded in advance (the accountant, 2026-12-21): the student stays
 * active, their enrolment active and their placement open, and the day is kept on the enrolment (`leaving_on`) until
 * it has passed (SettleLeavingDays then closes it, as a leaving on that day). Such a day must fall within the
 * enrolment's academic year (FieldError on left_on: a student who finishes the year has not left during it; this
 * narrows owner decision O15, which still holds for today and past days), and the student must be in a class this
 * year (there is nowhere else to keep the day). The coming-year choice is asked and applied at once, as for any
 * leaver. Saving it again with another day changes the day (today or earlier: they leave at once); CancelLeavingDay
 * takes it away.
 *
 * Every refusal is a FieldError naming the field, thrown before anything is written. None carries the CID. The
 * student given is changed only once the save has committed: a refused one leaves it as it was.
 */
final readonly class SaveStudent
{
    /** The unique indexes of students, by the field each speaks for. */
    private const array UNIQUE_INDEXES = [
        'cid' => 'students_school_id_cid_hash_unique',
        'admission_no' => 'students_school_id_admission_no_unique',
        'emis_code' => 'students_school_id_emis_code_unique',
        'application_no' => 'students_school_id_application_no_unique',
    ];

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

        // The save works on a copy: a refusal found after the student is filled (the coming-year void, say) rolls
        // the transaction back, and must leave the caller's model as it was too.
        $given = $student;
        $student = $given === null ? new Student : clone $given;
        $attributes = self::attributes($data, $student->exists);
        $leftOn = FieldInput::date($data['left_on'] ?? null, new FieldError('left_on', 'people.student.left_on_invalid'));
        $upcomingChoice = $data['upcoming_enrolment'] ?? null;
        $hasAllergies = array_key_exists('allergies', $data);
        $allergies = $hasAllergies ? FieldInput::text($data['allergies'], new FieldError('allergies', 'people.student.allergies_invalid'), FieldInput::MAX_LONG_TEXT) : null;

        try {
            $saved = Transactions::run(function () use ($student, $attributes, $leftOn, $upcomingChoice, $hasAllergies, $allergies): Student {
                $student = $this->save($student, $attributes, $leftOn, $upcomingChoice);

                if ($hasAllergies) {
                    $this->saveAllergies($student, $allergies);
                }

                return $student;
            });
        } catch (UniqueConstraintViolationException $e) {
            // Another save took the number or the CID between this one's check and its write; the transaction has
            // rolled back. Answer as the check would have.
            throw self::fieldErrorFor(Violation::constraint($e)) ?? $e;
        }

        if ($given === null) {
            return $saved;
        }

        // Only once committed (ReadmitStudent's way): the caller's copy shows what is stored.
        $given->setRawAttributes($saved->getAttributes(), true);
        $given->exists = true;

        return $given;
    }

    /**
     * The field a unique index of students speaks for. Decided on the index the database named: the statement's
     * text lists cid_hash on every insert that sets a CID, whichever index refused it.
     */
    public static function fieldErrorFor(?string $constraint): ?FieldError
    {
        $field = array_search($constraint, self::UNIQUE_INDEXES, true);

        return is_string($field) ? self::taken($field) : null;
    }

    /**
     * The fields unique within a school, each with the message key its refusal carries (the import checks a file
     * against the same list).
     *
     * @return array<string, string> field => message key
     */
    public static function uniqueFields(): array
    {
        return [
            'admission_no' => 'people.student.admission_no_taken',
            'emis_code' => 'people.student.emis_code_taken',
            'application_no' => 'people.student.application_no_taken',
            'cid' => 'people.student.cid_taken',
        ];
    }

    /** The refusal of a taken unique value; its key is uniqueFields()'s (string literals, for the key check). */
    private static function taken(string $field): FieldError
    {
        return match ($field) {
            'cid' => new FieldError('cid', 'people.student.cid_taken'),
            'admission_no' => new FieldError('admission_no', 'people.student.admission_no_taken'),
            'emis_code' => new FieldError('emis_code', 'people.student.emis_code_taken'),
            'application_no' => new FieldError('application_no', 'people.student.application_no_taken'),
            default => throw new LogicException("No unique index speaks for [{$field}]."),
        };
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function save(Student $student, array $attributes, ?string $leftOn, mixed $upcomingChoice): Student
    {
        foreach (['admission_no', 'emis_code', 'application_no'] as $column) {
            $value = $attributes[$column] ?? null;

            if (is_string($value) && $value !== $student->getAttribute($column)
                && Student::query()->where($column, $value)->whereKeyNot($student->getKey())->exists()) {
                throw self::taken($column);
            }
        }

        // An encrypted value given again unchanged is not written: re-encrypting it would audit a change.
        $stored = [
            'passport_no' => fn (string $passport): bool => $student->passport_no === $passport,
            'cid' => fn (string $cid): bool => $student->cidIs($cid),
        ];
        foreach ($stored as $key => $isStored) {
            $value = $attributes[$key] ?? null;

            if (is_string($value) && $isStored($value)) {
                unset($attributes[$key]);
            }
        }

        $cid = $attributes['cid'] ?? null;
        if (is_string($cid) && $student->cidTakenByAnother($cid)) {
            throw self::taken('cid');
        }

        $email = array_key_exists('email', $attributes) ? $attributes['email'] : $student->email;
        $phone = array_key_exists('phone', $attributes) ? $attributes['phone'] : $student->phone;
        $loginEnabled = array_key_exists('login_enabled', $attributes) ? $attributes['login_enabled'] : $student->login_enabled;

        if ($loginEnabled === true && $email === null && ($phone === null || ! SmsSwitch::on())) {
            throw new FieldError('login_enabled', 'people.student.login_needs_contact');
        }

        // Checked and locked before the student is touched, so a refused leaving date changes nothing.
        $leaving = $student->exists && ($attributes['status'] ?? null) === StudentStatus::Left && $student->status !== StudentStatus::Left;
        $today = $this->clock->today()->toDateString();
        $leavingOn = $leftOn ?? $today;
        // A day that has not come: recorded on the enrolment, and the student stays as they are until it has passed.
        $ahead = $leaving && $leavingOn > $today;

        if ($leaving) {
            // The student row first (Student::lockForRelatedWrite): an enrolment saved at the same moment is waited
            // for, and then closed below.
            Student::lockForRelatedWrite($student->id);
        }
        $closing = $leaving ? $this->enrolmentToClose($student, $leavingOn, $ahead) : null;
        [$choice, $upcoming] = $leaving ? $this->upcomingEnrolments($student, $upcomingChoice) : [null, []];

        if ($ahead) {
            unset($attributes['status']);
        }
        $student->fill($attributes)->save();

        if ($closing !== null) {
            [$enrolment, $placements, $on] = $closing;
            if ($ahead) {
                $enrolment->fill(['leaving_on' => $on])->save();
            } else {
                self::close($enrolment, $placements, $on);
            }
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
     * Ends the placements on $on and closes the enrolment as left on that day (a day kept in advance is used up).
     * For SaveStudent and SettleLeavingDays, under their locks.
     *
     * @param  list<EnrolmentPlacement>  $placements
     */
    public static function close(Enrolment $enrolment, array $placements, string $on): void
    {
        foreach ($placements as $placement) {
            $placement->fill(['ends_on' => $on])->save();
        }

        $enrolment->fill(['status' => EnrolmentStatus::Left, 'left_on' => $on, 'leaving_on' => null])->save();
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
            ->activeInUpcomingYear()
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
     * date to close them on; null when there is none. Enrolment first, then placements: PromoteYear's order. A day
     * $ahead (after today) needs that enrolment, and must fall within its year.
     *
     * @return array{0: Enrolment, 1: list<EnrolmentPlacement>, 2: string}|null
     */
    private function enrolmentToClose(Student $student, string $on, bool $ahead): ?array
    {
        $enrolment = Enrolment::query()
            ->where('student_id', $student->id)
            ->where('status', EnrolmentStatus::Active)
            ->whereHas('academicYear', fn (Builder $year) => $year->where('status', AcademicYearStatus::Current))
            ->lockForUpdate()
            ->first();

        if ($enrolment === null) {
            return $ahead ? throw new FieldError('left_on', 'people.student.left_on_ahead_no_class') : null;
        }

        // A day recorded in advance that has passed is the day the student left, even while it waits to be completed
        // (SettleLeavingDays, at the next entry into the school): it is not moved forward.
        if ($ahead && $enrolment->leaving_on !== null && $enrolment->leaving_on->toDateString() < $this->clock->today()->toDateString()) {
            throw new FieldError('left_on', 'people.student.leaving_day_passed');
        }

        if ($ahead && $on > $enrolment->academicYear->ends_on->toDateString()) {
            throw new FieldError('left_on', 'people.student.left_on_after_year');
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

        $parsers = self::fieldParsers();

        foreach ($parsers as $field => $parse) {
            if (array_key_exists($field, $data)) {
                $attributes[$field] = $parse($data[$field]);
            }
        }

        return $attributes;
    }

    /**
     * The optional fields' parsers, by field: each returns the stored form (null for blank) or throws its field's
     * FieldError. Each FieldError is built only for a field given, and before its value is read (none carries the
     * value). Public so the import checks a file's cells with these same rules.
     *
     * @return array<string, Closure(mixed): mixed>
     */
    public static function fieldParsers(): array
    {
        return [
            'email' => fn (mixed $v) => FieldInput::email($v, new FieldError('email', 'people.student.email_invalid')),
            'phone' => fn (mixed $v) => FieldInput::phone($v, new FieldError('phone', 'people.student.phone_invalid')),
            'date_of_birth' => fn (mixed $v) => FieldInput::date($v, new FieldError('date_of_birth', 'people.student.date_of_birth_invalid')),
            'gender' => fn (mixed $v) => self::optionalEnum($v, Gender::class, new FieldError('gender', 'people.student.gender_invalid')),
            'cid' => fn (mixed $v) => CidHasher::parse($v, new FieldError('cid', 'people.student.cid_invalid')),
            'nationality' => fn (mixed $v) => FieldInput::text($v, new FieldError('nationality', 'people.student.nationality_invalid')),
            'religion' => fn (mixed $v) => FieldInput::text($v, new FieldError('religion', 'people.student.religion_invalid')),
            'home_language' => fn (mixed $v) => FieldInput::text($v, new FieldError('home_language', 'people.student.home_language_invalid')),
            'previous_school' => fn (mixed $v) => FieldInput::text($v, new FieldError('previous_school', 'people.student.previous_school_invalid')),
            'previous_grade' => fn (mixed $v) => FieldInput::text($v, new FieldError('previous_grade', 'people.student.previous_grade_invalid')),
            'emis_code' => fn (mixed $v) => FieldInput::text($v, new FieldError('emis_code', 'people.student.emis_code_invalid')),
            'application_no' => fn (mixed $v) => FieldInput::text($v, new FieldError('application_no', 'people.student.application_no_invalid')),
            'application_date' => fn (mixed $v) => FieldInput::date($v, new FieldError('application_date', 'people.student.application_date_invalid')),
            'office_remarks' => fn (mixed $v) => FieldInput::text($v, new FieldError('office_remarks', 'people.student.office_remarks_invalid'), FieldInput::MAX_LONG_TEXT),
            // A passport number is an identity document number like the CID, so it shares the CID's limit.
            'passport_no' => fn (mixed $v) => FieldInput::text($v, new FieldError('passport_no', 'people.student.passport_no_invalid'), CidHasher::MAX),
            'present_village' => fn (mixed $v) => FieldInput::text($v, new FieldError('present_village', 'people.student.village_invalid')),
            'present_gewog' => fn (mixed $v) => FieldInput::text($v, new FieldError('present_gewog', 'people.student.gewog_invalid')),
            'present_dzongkhag' => fn (mixed $v) => self::optionalEnum($v, Dzongkhag::class, new FieldError('present_dzongkhag', 'people.student.dzongkhag_invalid')),
            'permanent_village' => fn (mixed $v) => FieldInput::text($v, new FieldError('permanent_village', 'people.student.village_invalid')),
            'permanent_gewog' => fn (mixed $v) => FieldInput::text($v, new FieldError('permanent_gewog', 'people.student.gewog_invalid')),
            'permanent_dzongkhag' => fn (mixed $v) => self::optionalEnum($v, Dzongkhag::class, new FieldError('permanent_dzongkhag', 'people.student.dzongkhag_invalid')),
            'login_enabled' => fn (mixed $v) => FieldInput::bool($v, new FieldError('login_enabled', 'people.student.login_enabled_invalid')),
            'status' => fn (mixed $v) => FieldInput::enum($v, StudentStatus::class, new FieldError('status', 'people.student.status_invalid')),
        ];
    }

    /**
     * A case of $enum, or null when blank.
     *
     * @template TEnum of \BackedEnum
     *
     * @param  class-string<TEnum>  $enum
     * @return TEnum|null
     */
    private static function optionalEnum(mixed $value, string $enum, FieldError $invalid): ?\BackedEnum
    {
        return $value === null || $value === '' ? null : FieldInput::enum($value, $enum, $invalid);
    }
}
