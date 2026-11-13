<?php

declare(strict_types=1);

namespace App\Modules\People\Actions;

use App\Modules\People\Gender;
use App\Modules\People\Models\Student;
use App\Modules\People\StudentStatus;
use App\Modules\People\Support\CidHasher;
use App\Modules\People\Support\FieldInput;
use App\Platform\Http\FieldError;
use App\Platform\Identity\IdentityBinder;
use App\Platform\Identity\SubjectKind;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Creates or updates a student of the current school in one transaction, and brings their login bindings in
 * line (ReconcilesLogins on save, and IdentityBinder::contactChanged, as SaveStaff does): a contact, login_enabled
 * or status change can add or remove the student's binding; leaving removes it.
 *
 * Keys of $data, each optional on update (an absent key leaves the value as it is):
 *  - first_name, last_name, admission_no: required on create, never blank; admission_no unique within the school;
 *  - email, phone: normalised as for staff; blank means none;
 *  - date_of_birth: Y-m-d or blank; gender: male|female|other or blank;
 *  - cid: spaces ignored; blank means none; stored encrypted with a blind index, unique within the school;
 *  - login_enabled: true only while the student has an email or a phone (PRD 6.2);
 *  - status: active|left.
 * Every refusal is a FieldError naming the field, thrown before anything is written. None carries the CID.
 */
final readonly class SaveStudent
{
    public function __construct(
        private CurrentSchool $current,
        private IdentityBinder $binder,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(array $data, ?Student $student = null): Student
    {
        $this->current->require();

        $student ??= new Student;
        $attributes = self::attributes($data, $student->exists);

        try {
            return DB::transaction(fn (): Student => $this->save($student, $attributes));
        } catch (UniqueConstraintViolationException $e) {
            // Another save took the number or the CID between this one's check and its write; the transaction has
            // rolled back. Answer as the check would have.
            throw match (true) {
                str_contains($e->getMessage(), 'cid_hash') => new FieldError('cid', 'people.student.cid_taken'),
                str_contains($e->getMessage(), 'admission_no') => new FieldError('admission_no', 'people.student.admission_no_taken'),
                default => $e,
            };
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function save(Student $student, array $attributes): Student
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

        $student->fill($attributes)->save();

        $this->binder->contactChanged(SubjectKind::Student, $student->id, null, null, $student->email, $student->phone);

        return $student;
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
            $cid = FieldInput::text($data['cid'], new FieldError('cid', 'people.student.cid_invalid'));
            $attributes['cid'] = $cid === null ? null : CidHasher::normalize($cid);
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
