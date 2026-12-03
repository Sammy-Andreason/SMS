<?php

declare(strict_types=1);

namespace App\Modules\People\Livewire\Students;

use App\Modules\People\Dzongkhag;
use App\Modules\People\Gender;
use App\Modules\People\GuardianRole;
use App\Modules\People\Models\GuardianStudent;
use App\Modules\People\Models\Student;
use BackedEnum;
use DateTimeInterface;
use Illuminate\Support\Str;

/**
 * The student record as the admission form groups it (ARCHITECTURE 3.15, PRD 6.1b): the student's own fields by
 * section, the three guardian slots and the emergency contacts, as Livewire state (camelCase keys, strings), and
 * the same state as the Actions' data (snake_case keys) or as read-only rows to show. Shared by the add and edit
 * form and the student page, so the three say the same thing in the same order. Nothing in it says whether the
 * student or a guardian has a login.
 */
trait StudentRecordFields
{
    /** The record's sections as tabs (the edit form and the student page). */
    public const array TABS = ['student', 'previous', 'parents', 'address', 'emergency', 'office', 'questionnaire'];

    /**
     * The student's own fields (SaveStudent's keys), by the section of the form they are on.
     *
     * @var array<string, list<string>>
     */
    private const array STUDENT_FIELDS = [
        'student' => [
            'first_name', 'last_name', 'admission_no', 'date_of_birth', 'gender', 'nationality', 'cid', 'passport_no',
            'emis_code', 'religion', 'home_language', 'email', 'phone', 'login_enabled',
        ],
        'previous' => ['previous_school', 'previous_grade'],
        'address' => ['present_village', 'present_gewog', 'present_dzongkhag', 'permanent_village', 'permanent_gewog', 'permanent_dzongkhag'],
        'office' => ['application_date', 'application_no', 'office_remarks'],
    ];

    /** Each section's heading. */
    private const array SECTION_LABELS = [
        'student' => 'people.students.section.student',
        'previous' => 'people.students.section.previous',
        'parents' => 'people.students.section.parents',
        'address' => 'people.students.section.address',
        'emergency' => 'people.students.section.emergency',
        'office' => 'people.students.section.office',
        'questionnaire' => 'people.students.section.questionnaire',
        'review' => 'people.students.section.review',
    ];

    /** Identity document numbers: shown only to those who may edit the student. */
    private const array MANAGERS_ONLY = ['cid', 'passport_no'];

    /** @var list<string> a guardian slot's fields (SaveGuardian's, and relationship for the Guardian slot) */
    private const array GUARDIAN_FIELDS = ['name', 'cid', 'occupation', 'work_address', 'phone', 'email', 'relationship'];

    /**
     * The student's own fields. Not `$student`: Livewire would assign the route's {student} to it.
     *
     * @var array<string, string|bool> field (camelCase) => value
     */
    public array $details = [];

    /** @var array<string, array<string, string>> slot => field (camelCase) => value */
    public array $guardians = [];

    /** The slot of the primary guardian ('' for none chosen). */
    public string $primaryGuardian = '';

    /** @var list<array{name: string, relationship: string, phone: string}> */
    public array $emergencyContacts = [];

    /** @var array<string, array<string, string>> this request's optionsOf(), by enum (not state: private) */
    private array $options = [];

    /** Every field blank, one emergency contact row. */
    protected function blankRecord(): void
    {
        foreach (self::STUDENT_FIELDS as $fields) {
            foreach ($fields as $field) {
                $this->details[Str::camel($field)] = $field === 'login_enabled' ? false : '';
            }
        }

        foreach (GuardianRole::cases() as $role) {
            foreach (self::GUARDIAN_FIELDS as $field) {
                $this->guardians[$role->value][Str::camel($field)] = '';
            }
        }

        $this->primaryGuardian = '';
        $this->emergencyContacts = [self::blankContact()];
    }

    /**
     * The stored student, guardians and emergency contacts, as the form shows them. Without $identityNumbers the
     * CID and passport numbers (the student's and the guardians') stay blank and are never decrypted: the state
     * goes to the browser with the page.
     */
    protected function fillRecord(Student $student, bool $identityNumbers = true): void
    {
        $this->fillDetails($student, $identityNumbers);
        $this->fillGuardians($student, $identityNumbers);
        $this->fillContacts($student);
    }

    /** The student's own fields as stored (fillRecord()'s first part). */
    protected function fillDetails(Student $student, bool $identityNumbers = true): void
    {
        foreach (self::STUDENT_FIELDS as $fields) {
            foreach ($fields as $field) {
                $this->details[Str::camel($field)] = match (true) {
                    $field === 'login_enabled' => $student->login_enabled === true,
                    ! $identityNumbers && in_array($field, self::MANAGERS_ONLY, true) => '',
                    default => self::shown($student->getAttribute($field)),
                };
            }
        }
    }

    /** The guardian slots and the primary one as stored, current links only (fillRecord()'s second part). */
    protected function fillGuardians(Student $student, bool $identityNumbers = true): void
    {
        foreach (GuardianRole::cases() as $role) {
            foreach (self::GUARDIAN_FIELDS as $field) {
                $this->guardians[$role->value][Str::camel($field)] = '';
            }
        }
        $this->primaryGuardian = '';

        foreach (GuardianStudent::query()->current()->where('student_id', $student->id)->whereNotNull('role')->with('guardian')->get() as $link) {
            $slot = $link->role?->value;

            if ($slot === null) {
                continue;
            }

            foreach (self::GUARDIAN_FIELDS as $field) {
                if ($identityNumbers || $field !== 'cid') {
                    $this->guardians[$slot][Str::camel($field)] = self::shown($field === 'relationship' ? $link->relationship : $link->guardian?->getAttribute($field));
                }
            }

            if ($link->is_primary) {
                $this->primaryGuardian = $slot;
            }
        }
    }

    /** The emergency contacts as stored, or one blank row (fillRecord()'s last part). */
    protected function fillContacts(Student $student): void
    {
        $contacts = [];
        foreach ($student->emergencyContacts()->orderBy('id')->get() as $contact) {
            $contacts[] = ['name' => $contact->name, 'relationship' => $contact->relationship ?? '', 'phone' => $contact->phone];
        }
        $this->emergencyContacts = $contacts === [] ? [self::blankContact()] : $contacts;
    }

    /**
     * SaveStudent's data for the given sections of the form.
     *
     * @param  list<string>  $sections
     * @return array<string, mixed>
     */
    protected function studentData(array $sections): array
    {
        $data = [];
        foreach ($sections as $section) {
            foreach (self::STUDENT_FIELDS[$section] ?? [] as $field) {
                $data[$field] = $this->details[Str::camel($field)] ?? null;
            }
        }

        return $data;
    }

    /**
     * The guardian slots with anything typed in them (a slot left blank is skipped), as SaveStudentGuardians takes
     * them.
     *
     * @return array<string, array<string, string>>
     */
    protected function guardianSlots(): array
    {
        $slots = [];
        foreach ($this->guardians as $slot => $fields) {
            $data = [];
            foreach (self::GUARDIAN_FIELDS as $field) {
                if ($field === 'relationship' && $slot !== GuardianRole::Guardian->value) {
                    continue;
                }
                $data[$field] = trim($fields[Str::camel($field)] ?? '');
            }

            if (implode('', $data) !== '') {
                $slots[$slot] = $data;
            }
        }

        return $slots;
    }

    /**
     * The primary guardian's slot: the one chosen, if it is filled in, else the first filled slot.
     *
     * @param  array<string, array<string, string>>|null  $slots  guardianSlots(), when the caller has them
     */
    protected function primarySlot(?array $slots = null): ?string
    {
        $filled = array_keys($slots ?? $this->guardianSlots());

        return in_array($this->primaryGuardian, $filled, true) ? $this->primaryGuardian : ($filled[0] ?? null);
    }

    /**
     * The emergency contact rows with anything typed in them, as SaveEmergencyContacts takes them.
     *
     * @return list<array{name: string, relationship: string, phone: string}>
     */
    protected function contactRows(): array
    {
        return array_values(array_filter(
            $this->emergencyContacts,
            fn (array $row): bool => trim($row['name'].$row['relationship'].$row['phone']) !== '',
        ));
    }

    /**
     * The record as rows to read, by section: label => value ('' left out). CID and passport only for $managers.
     * With $only, just that section's rows are built (every other section is there, empty).
     *
     * @return array<string, list<array{label: string, value: string}>>
     */
    protected function summary(bool $managers, ?string $only = null): array
    {
        $summary = [];
        $wanted = fn (string $section): bool => $only === null || $only === $section;

        foreach (array_filter(self::STUDENT_FIELDS, $wanted, ARRAY_FILTER_USE_KEY) as $section => $fields) {
            foreach ($fields as $field) {
                if (! $managers && in_array($field, self::MANAGERS_ONLY, true)) {
                    continue;
                }
                $value = $this->details[Str::camel($field)] ?? '';
                $summary[$section][] = ['label' => (string) __('people.students.field.'.$field), 'value' => $this->shownValue($field, $value)];
            }
        }

        if ($wanted('parents')) {
            $slots = $this->guardianSlots();
            foreach ($slots as $slot => $fields) {
                foreach ($fields as $field => $value) {
                    if (! $managers && $field === 'cid') {
                        continue;
                    }
                    $summary['parents'][] = ['label' => ($this->optionsOf(GuardianRole::class)[$slot] ?? $slot).' · '.__('people.students.guardian.'.$field), 'value' => $value];
                }
            }
            $primary = $this->primarySlot($slots);
            if ($primary !== null) {
                $summary['parents'][] = ['label' => (string) __('people.students.guardian.primary'), 'value' => $this->optionsOf(GuardianRole::class)[$primary] ?? $primary];
            }
        }

        foreach ($wanted('emergency') ? $this->contactRows() : [] as $i => $row) {
            $summary['emergency'][] = [
                'label' => (string) __('people.students.emergency.contact', ['n' => $i + 1]),
                'value' => implode(' · ', array_filter([$row['name'], $row['relationship'], $row['phone']])),
            ];
        }

        // In the form's order of sections, each without its blank rows.
        $ordered = [];
        foreach (array_keys(self::SECTION_LABELS) as $section) {
            $ordered[$section] = array_values(array_filter($summary[$section] ?? [], fn (array $row): bool => $row['value'] !== ''));
        }

        return $ordered;
    }

    /**
     * The form's name for each of the student's own fields as the Actions name them (`student.first_name`).
     *
     * @return array<string, string>
     */
    protected static function detailFieldNames(): array
    {
        $names = [];
        foreach (self::STUDENT_FIELDS as $fields) {
            foreach ($fields as $field) {
                $names['student.'.$field] = 'details.'.Str::camel($field);
            }
        }

        return $names;
    }

    /** @return array<string, string> section => its heading */
    protected static function sectionLabels(): array
    {
        return array_map(fn (string $key): string => (string) __($key), self::SECTION_LABELS);
    }

    /**
     * An enum's cases as a picker's options, built once per request.
     *
     * @param  class-string<Gender|Dzongkhag|GuardianRole>  $enum
     * @return array<string, string> value => label
     */
    protected function optionsOf(string $enum): array
    {
        if (! isset($this->options[$enum])) {
            $this->options[$enum] = [];
            foreach ($enum::cases() as $case) {
                $this->options[$enum][$case->value] = $case->label();
            }
        }

        return $this->options[$enum];
    }

    private function shownValue(string $field, string|bool $value): string
    {
        return match (true) {
            is_bool($value) => (string) __($value ? 'people.students.yes' : 'people.students.no'),
            $value === '' => '',
            $field === 'gender' => $this->optionsOf(Gender::class)[$value] ?? $value,
            str_ends_with($field, '_dzongkhag') => $this->optionsOf(Dzongkhag::class)[$value] ?? $value,
            default => $value,
        };
    }

    private static function shown(mixed $value): string
    {
        return match (true) {
            $value instanceof BackedEnum => (string) $value->value,
            $value instanceof DateTimeInterface => $value->format('Y-m-d'),
            is_scalar($value) => (string) $value,
            default => '',
        };
    }

    /** @return array{name: string, relationship: string, phone: string} */
    private static function blankContact(): array
    {
        return ['name' => '', 'relationship' => '', 'phone' => ''];
    }
}
