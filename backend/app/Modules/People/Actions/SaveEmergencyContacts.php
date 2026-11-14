<?php

declare(strict_types=1);

namespace App\Modules\People\Actions;

use App\Modules\People\Models\Student;
use App\Modules\People\Models\StudentEmergencyContact;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\CurrentSchool;
use Closure;

/**
 * Sets exactly who a student's emergency contacts are (the admission form's section F), in one transaction: at
 * most MAX, each with a name and a phone (normalised as every phone is) and optionally a relationship. A contact
 * given twice counts once.
 *
 * The set is replaced the way SyncClassSubjects replaces a class's subjects (ARCHITECTURE 3.4, the one exception to
 * "no deletes from a screen"): a row whose name, relationship and phone are all still given is kept, so its history
 * is not rewritten; every other row is deleted through the model, so the audit records `.deleted`; the rest are
 * created. These phones never become sign-in contacts (no identity lookup reads the table).
 *
 * Each $contacts entry: name (required), phone (required), relationship (blank means none). Refusals are
 * FieldErrors on emergency_contacts (too many, or an entry that is not a list of fields) or on
 * "emergency_contacts.{index}.{field}", thrown before anything is written.
 */
final readonly class SaveEmergencyContacts
{
    /** The most emergency contacts a student has (the paper form has room for one; screens offer a few). */
    public const int MAX = 3;

    public function __construct(private CurrentSchool $current) {}

    /**
     * Typed loosely on purpose: the contacts come from a screen, and each is checked before any query.
     *
     * @param  array<mixed>  $contacts
     * @return list<StudentEmergencyContact> the student's contacts after the save, oldest first
     */
    public function handle(Student $student, array $contacts): array
    {
        $this->current->require();

        $wanted = self::parse($contacts);

        return Transactions::run(function () use ($student, $wanted): array {
            // The student first, so two first saves at once cannot both add up to MAX.
            Student::lockForRelatedWrite($student->id);

            $result = [];
            $kept = [];
            foreach (StudentEmergencyContact::query()->where('student_id', $student->id)->orderBy('id')->lockForUpdate()->get() as $row) {
                $key = self::key($row->name, $row->relationship, $row->phone);

                if (isset($wanted[$key]) && ! isset($kept[$key])) {
                    $kept[$key] = true;
                    $result[] = $row;
                } else {
                    $row->delete();
                }
            }

            // Created after the kept rows, so (uuid v7) the list stays oldest first.
            foreach ($wanted as $key => $contact) {
                if (! isset($kept[$key])) {
                    $result[] = StudentEmergencyContact::query()->create(['student_id' => $student->id, ...$contact]);
                }
            }

            return $result;
        });
    }

    /**
     * @param  array<mixed>  $contacts
     * @return array<string, array{name: string, relationship: string|null, phone: string}> by key, in the given order
     */
    private static function parse(array $contacts): array
    {
        if (! array_is_list($contacts)) {
            throw new FieldError('emergency_contacts', 'people.emergency_contact.invalid');
        }

        if (count($contacts) > self::MAX) {
            throw new FieldError('emergency_contacts', 'people.emergency_contact.too_many');
        }

        $wanted = [];
        foreach ($contacts as $index => $contact) {
            if (! is_array($contact)) {
                throw new FieldError('emergency_contacts', 'people.emergency_contact.invalid');
            }

            $parsers = self::fieldParsers($index);
            $name = $parsers['name']($contact['name'] ?? null);
            $phone = $parsers['phone']($contact['phone'] ?? null);
            $relationship = array_key_exists('relationship', $contact) ? $parsers['relationship']($contact['relationship']) : null;

            $wanted[self::key($name, $relationship, $phone)] = ['name' => $name, 'relationship' => $relationship, 'phone' => $phone];
        }

        return $wanted;
    }

    /**
     * The parsers of one contact's fields (the $index-th): name and phone are required, the relationship is
     * optional. Each FieldError is on "emergency_contacts.{index}.{field}" and carries no value. Public so the
     * import checks a file's cells with these same rules.
     *
     * @return array{name: Closure(mixed): string, phone: Closure(mixed): string, relationship: Closure(mixed): ?string}
     */
    public static function fieldParsers(int $index = 0): array
    {
        return [
            'name' => fn (mixed $v): string => FieldInput::text($v, new FieldError("emergency_contacts.{$index}.name", 'people.emergency_contact.name_required'))
                ?? throw new FieldError("emergency_contacts.{$index}.name", 'people.emergency_contact.name_required'),
            'phone' => fn (mixed $v): string => FieldInput::phone($v, new FieldError("emergency_contacts.{$index}.phone", 'people.emergency_contact.phone_invalid'))
                ?? throw new FieldError("emergency_contacts.{$index}.phone", 'people.emergency_contact.phone_required'),
            'relationship' => fn (mixed $v): ?string => FieldInput::text($v, new FieldError("emergency_contacts.{$index}.relationship", 'people.emergency_contact.relationship_invalid')),
        ];
    }

    private static function key(string $name, ?string $relationship, string $phone): string
    {
        return json_encode([$name, $relationship, $phone], JSON_THROW_ON_ERROR);
    }
}
