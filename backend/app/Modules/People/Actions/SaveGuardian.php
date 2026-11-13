<?php

declare(strict_types=1);

namespace App\Modules\People\Actions;

use App\Modules\People\GuardianContactMismatch;
use App\Modules\People\Models\Guardian;
use App\Platform\Database\Violation;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Identity\IdentityBinder;
use App\Platform\Identity\SubjectKind;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Creates, reuses or updates a guardian of the current school in one transaction, then brings their login
 * bindings in line (ReconcilesLogins on save, and IdentityBinder::contactChanged, as SaveStaff does).
 *
 * A school has one guardian per phone and per email (siblings share their parent's record). So with no $guardian
 * given, a guardian of this school with the same phone or email is reused: it keeps its name, and a contact or
 * relation it lacks is filled in. Refused with GuardianContactMismatch (field phone) when the phone and the email
 * belong to two different guardians, or a given contact differs from the matched guardian's. Updating a guardian
 * onto another guardian's phone or email is refused the same way. Only this school's guardians are compared.
 *
 * Reuse is visible to the caller (owner decision O8): the returned guardian's `wasRecentlyCreated` is true when
 * this call created the record and false when it returned one the school already had. The add-guardian screen
 * (Task 14) reads it to ask "this number belongs to ...; use that record?" before linking a student.
 *
 * Keys of $data: name (required for a new guardian), email, phone (normalised; blank means none), relation (text).
 */
final readonly class SaveGuardian
{
    /** The two partial unique indexes behind "one guardian per phone and per email" (2026_11_17_000002). */
    public const array CONTACT_INDEXES = ['guardians_school_id_phone_unique', 'guardians_school_id_email_unique'];

    public function __construct(
        private CurrentSchool $current,
        private IdentityBinder $binder,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(array $data, ?Guardian $guardian = null): Guardian
    {
        $this->current->require();

        $attributes = self::attributes($data, $guardian !== null);

        try {
            return $this->attempt($attributes, $guardian);
        } catch (UniqueConstraintViolationException $e) {
            // Only a contact collision is answered here; any other unique index is not this Action's to explain.
            if (! Violation::is($e, ...self::CONTACT_INDEXES)) {
                throw $e;
            }

            if ($guardian !== null) {
                throw new GuardianContactMismatch;
            }

            // Another save created a guardian with this contact between our lookup and our insert (a sibling
            // entered twice at once). The transaction has rolled back; look again, which now finds it.
            try {
                return $this->attempt($attributes, null);
            } catch (UniqueConstraintViolationException $again) {
                throw Violation::is($again, ...self::CONTACT_INDEXES) ? new GuardianContactMismatch : $again;
            }
        }
    }

    /**
     * @param  array<string, string|null>  $attributes
     */
    private function attempt(array $attributes, ?Guardian $guardian): Guardian
    {
        return DB::transaction(function () use ($attributes, $guardian): Guardian {
            $guardian = $guardian === null ? $this->reuseOrNew($attributes) : $this->checkedUpdate($guardian, $attributes);
            $guardian->save();

            $this->binder->contactChanged(SubjectKind::Guardian, $guardian->id, null, null, $guardian->email, $guardian->phone);

            return $guardian;
        });
    }

    /**
     * @param  array<string, string|null>  $attributes
     */
    private function reuseOrNew(array $attributes): Guardian
    {
        $phone = $attributes['phone'] ?? null;
        $email = $attributes['email'] ?? null;
        $byPhone = $phone === null ? null : Guardian::query()->where('phone', $phone)->lockForUpdate()->first();
        $byEmail = $email === null ? null : Guardian::query()->where('email', $email)->lockForUpdate()->first();

        if ($byPhone !== null && $byEmail !== null && $byPhone->id !== $byEmail->id) {
            throw new GuardianContactMismatch;
        }

        $match = $byPhone ?? $byEmail;

        if ($match === null) {
            return (new Guardian)->fill($attributes);
        }

        if (($phone !== null && $match->phone !== null && $match->phone !== $phone)
            || ($email !== null && $match->email !== null && $match->email !== $email)) {
            throw new GuardianContactMismatch;
        }

        return $match->fill([
            'phone' => $match->phone ?? $phone,
            'email' => $match->email ?? $email,
            'relation' => $match->relation ?? ($attributes['relation'] ?? null),
        ]);
    }

    /**
     * @param  array<string, string|null>  $attributes
     */
    private function checkedUpdate(Guardian $guardian, array $attributes): Guardian
    {
        foreach (['phone', 'email'] as $column) {
            $value = $attributes[$column] ?? null;

            if ($value !== null && Guardian::query()->where($column, $value)->whereKeyNot($guardian->getKey())->exists()) {
                throw new GuardianContactMismatch;
            }
        }

        return $guardian->fill($attributes);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, string|null>
     */
    private static function attributes(array $data, bool $exists): array
    {
        $attributes = [];

        if (array_key_exists('name', $data) || ! $exists) {
            $attributes['name'] = FieldInput::text($data['name'] ?? null, new FieldError('name', 'people.guardian.name_required'))
                ?? throw new FieldError('name', 'people.guardian.name_required');
        }

        if (array_key_exists('email', $data)) {
            $attributes['email'] = FieldInput::email($data['email'], new FieldError('email', 'people.guardian.email_invalid'));
        }

        if (array_key_exists('phone', $data)) {
            $attributes['phone'] = FieldInput::phone($data['phone'], new FieldError('phone', 'people.guardian.phone_invalid'));
        }

        if (array_key_exists('relation', $data)) {
            $attributes['relation'] = FieldInput::text($data['relation'], new FieldError('relation', 'people.guardian.relation_invalid'));
        }

        return $attributes;
    }
}
