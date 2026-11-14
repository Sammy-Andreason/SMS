<?php

declare(strict_types=1);

namespace App\Modules\People\Actions;

use App\Modules\People\GuardianContactMismatch;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Support\CidHasher;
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
 * A school has one guardian per phone, per email and per CID (siblings share their parent's record). So with no
 * $guardian given, a guardian of this school with the same phone, email or CID is reused: it keeps its name, and a
 * contact, CID, relation, occupation or work address it lacks is filled in. Refused with GuardianContactMismatch
 * (field phone) when the phone and the email belong to two different guardians, or a given contact differs from
 * the matched guardian's; on field cid when the CID belongs to a different guardian than the phone or email does,
 * or the matched guardian has another CID. Updating a guardian onto another guardian's phone, email or CID is
 * refused the same way. Only this school's guardians are compared.
 *
 * Reuse is visible to the caller (owner decision O8): the returned guardian's `wasRecentlyCreated` is true when
 * this call created the record and false when it returned one the school already had. The add-guardian screen
 * (Task 14) reads it to ask "this number belongs to ...; use that record?" before linking a student.
 *
 * Keys of $data: name (required for a new guardian), email, phone (normalised; blank means none), relation and
 * occupation (text, at most 255 characters), work_address (at most 500), cid (a CID or passport number, free text:
 * spaces ignored, at most SaveStudent::CID_MAX characters, stored encrypted with a blind index, never in the audit
 * log or an error).
 */
final readonly class SaveGuardian
{
    /** The two partial unique indexes behind "one guardian per phone and per email" (2026_11_17_000002). */
    public const array CONTACT_INDEXES = ['guardians_school_id_phone_unique', 'guardians_school_id_email_unique'];

    /** The partial unique index behind "one guardian per CID" (2026_11_20_000002). */
    public const string CID_INDEX = 'guardians_school_id_cid_hash_unique';

    /** The longest work address stored. */
    public const int WORK_ADDRESS_MAX = 500;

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
            // Only a contact or CID collision is answered here; any other unique index is not this Action's to explain.
            $mismatch = self::mismatchFor($e) ?? throw $e;

            if ($guardian !== null) {
                throw $mismatch;
            }

            // Another save created a guardian with this contact between our lookup and our insert (a sibling
            // entered twice at once). The transaction has rolled back; look again, which now finds it.
            try {
                return $this->attempt($attributes, null);
            } catch (UniqueConstraintViolationException $again) {
                throw self::mismatchFor($again) ?? $again;
            }
        }
    }

    private static function mismatchFor(UniqueConstraintViolationException $e): ?GuardianContactMismatch
    {
        return match (true) {
            Violation::is($e, ...self::CONTACT_INDEXES) => new GuardianContactMismatch,
            Violation::is($e, self::CID_INDEX) => GuardianContactMismatch::onCid(),
            default => null,
        };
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
        $cid = $attributes['cid'] ?? null;
        $cidHash = $cid === null ? null : CidHasher::hash($cid);
        $byPhone = $phone === null ? null : Guardian::query()->where('phone', $phone)->lockForUpdate()->first();
        $byEmail = $email === null ? null : Guardian::query()->where('email', $email)->lockForUpdate()->first();
        $byCid = $cidHash === null ? null : Guardian::query()->where('cid_hash', $cidHash)->lockForUpdate()->first();

        if ($byPhone !== null && $byEmail !== null && $byPhone->id !== $byEmail->id) {
            throw new GuardianContactMismatch;
        }

        $byContact = $byPhone ?? $byEmail;

        if ($byCid !== null && $byContact !== null && $byCid->id !== $byContact->id) {
            throw GuardianContactMismatch::onCid();
        }

        $match = $byContact ?? $byCid;

        if ($match === null) {
            return (new Guardian)->fill($attributes);
        }

        if (($phone !== null && $match->phone !== null && $match->phone !== $phone)
            || ($email !== null && $match->email !== null && $match->email !== $email)) {
            throw new GuardianContactMismatch;
        }

        if ($cidHash !== null && $match->cid_hash !== null && $match->cid_hash !== $cidHash) {
            throw GuardianContactMismatch::onCid();
        }

        $fill = [];
        foreach (['phone', 'email', 'relation', 'occupation', 'work_address'] as $column) {
            $fill[$column] = $match->getAttribute($column) ?? ($attributes[$column] ?? null);
        }

        if ($match->cid_hash === null && $cid !== null) {
            $fill['cid'] = $cid;
        }

        return $match->fill($fill);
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

        if (array_key_exists('cid', $attributes)) {
            $cid = $attributes['cid'];
            $hash = $cid === null ? null : CidHasher::hash($cid);

            if ($hash !== null && $hash === $guardian->cid_hash) {
                // Unchanged: keep the stored ciphertext rather than re-encrypt (which would audit a change).
                unset($attributes['cid']);
            } elseif ($hash !== null && Guardian::query()->where('cid_hash', $hash)->whereKeyNot($guardian->getKey())->exists()) {
                throw GuardianContactMismatch::onCid();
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

        if (array_key_exists('occupation', $data)) {
            $attributes['occupation'] = FieldInput::text($data['occupation'], new FieldError('occupation', 'people.guardian.occupation_invalid'));
        }

        if (array_key_exists('work_address', $data)) {
            $attributes['work_address'] = FieldInput::text($data['work_address'], new FieldError('work_address', 'people.guardian.work_address_invalid'), self::WORK_ADDRESS_MAX);
        }

        if (array_key_exists('cid', $data)) {
            // Free text, as a student's. The FieldError is built before the value is read and never carries it.
            $invalid = new FieldError('cid', 'people.guardian.cid_invalid');
            $cid = FieldInput::text($data['cid'], $invalid);
            $cid = $cid === null ? '' : CidHasher::normalize($cid);

            if (mb_strlen($cid) > SaveStudent::CID_MAX) {
                throw $invalid;
            }

            $attributes['cid'] = $cid === '' ? null : $cid;
        }

        return $attributes;
    }
}
