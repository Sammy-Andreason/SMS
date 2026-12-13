<?php

declare(strict_types=1);

namespace App\Modules\People\Actions;

use App\Modules\People\GuardianContactMismatch;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Support\CidHasher;
use App\Modules\People\Support\GuardianMatch;
use App\Platform\Database\Violation;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Identity\IdentityBinder;
use App\Platform\Identity\SubjectKind;
use App\Platform\Tenancy\CurrentSchool;
use Closure;
use Illuminate\Database\Eloquent\Builder;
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
 * Every save leaves the guardian with an email (people.guardian.email_required on field email): a new guardian, an
 * edit of one stored without it, and a reuse matched by phone or CID onto one that has none all need it given.
 * Guardians stored without an email before the rule stay as they are until saved here (GuardiansWithoutEmail).
 *
 * Keys of $data are Guardian's fillable columns (name required for a new guardian, blank means none). The cid is a
 * CID or passport number (CidHasher::parse), stored encrypted with a blind index, never logged.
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
            Violation::is($e, ...self::CONTACT_INDEXES) => GuardianContactMismatch::onContact(),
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

            // Every parent has an email (owner, 2026-12-12): the app signs them in with a code sent to it. Checked
            // after matching, so an edit, or a reuse onto a guardian stored without one, needs one given too.
            if ($guardian->email === null) {
                throw new FieldError('email', 'people.guardian.email_required');
            }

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

        // One locked query for every guardian the given phone, email or CID points at; matched up below.
        $given = array_filter(['phone' => $phone, 'email' => $email, 'cid_hash' => $cidHash], fn (?string $value): bool => $value !== null);
        if ($given === []) {
            return (new Guardian)->fill($attributes);
        }

        $found = Guardian::query()
            ->where(function (Builder $query) use ($given): void {
                foreach ($given as $column => $value) {
                    $query->orWhere($column, $value);
                }
            })
            ->lockForUpdate()
            ->get();

        $candidates = [];
        foreach ($found as $guardian) {
            $candidates[$guardian->id] = ['phone' => $guardian->phone, 'email' => $guardian->email, 'cid_hash' => $guardian->cid_hash];
        }

        $decision = GuardianMatch::decide($phone, $email, $cidHash, $candidates);
        match ($decision['mismatch']) {
            'phone' => throw GuardianContactMismatch::onContact(),
            'cid' => throw GuardianContactMismatch::onCid(),
            null => null,
        };

        $match = $decision['key'] === null ? null : $found->firstWhere('id', $decision['key']);

        if ($match === null) {
            return (new Guardian)->fill($attributes);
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
                throw GuardianContactMismatch::onContact();
            }
        }

        $cid = $attributes['cid'] ?? null;
        if (is_string($cid) && $guardian->cidIs($cid)) {
            // Unchanged: re-encrypting it would audit a change.
            unset($attributes['cid']);
        } elseif (is_string($cid) && $guardian->cidTakenByAnother($cid)) {
            throw GuardianContactMismatch::onCid();
        }

        return $guardian->fill($attributes);
    }

    /**
     * The optional fields' parsers, by field: each returns the stored form (null for blank) or throws its field's
     * FieldError, built only for a field given and before its value is read (none carries the value). Public so
     * the import checks a file's cells with these same rules.
     *
     * @return array<string, Closure(mixed): ?string>
     */
    public static function fieldParsers(): array
    {
        return [
            'email' => fn (mixed $v) => FieldInput::email($v, new FieldError('email', 'people.guardian.email_invalid')),
            'phone' => fn (mixed $v) => FieldInput::phone($v, new FieldError('phone', 'people.guardian.phone_invalid')),
            'relation' => fn (mixed $v) => FieldInput::text($v, new FieldError('relation', 'people.guardian.relation_invalid')),
            'occupation' => fn (mixed $v) => FieldInput::text($v, new FieldError('occupation', 'people.guardian.occupation_invalid')),
            'work_address' => fn (mixed $v) => FieldInput::text($v, new FieldError('work_address', 'people.guardian.work_address_invalid'), self::WORK_ADDRESS_MAX),
            'cid' => fn (mixed $v) => CidHasher::parse($v, new FieldError('cid', 'people.guardian.cid_invalid')),
        ];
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

        foreach (self::fieldParsers() as $field => $parse) {
            if (array_key_exists($field, $data)) {
                $attributes[$field] = $parse($data[$field]);
            }
        }

        return $attributes;
    }
}
