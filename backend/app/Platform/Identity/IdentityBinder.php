<?php

declare(strict_types=1);

namespace App\Platform\Identity;

use App\Platform\Identity\Models\User;
use App\Platform\Identity\Models\UserIdentifier;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use App\Platform\Tenancy\SchoolSwitchInTransaction;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The only writer of school_logins (ARCHITECTURE 3.12). A login reaches a school record only through a
 * contact its owner proved by OTP. A school's own edits can remove bindings, or bind a contact someone has
 * already proved, but never create or change a user or an identifier.
 */
final class IdentityBinder
{
    public function __construct(
        private readonly ContactDirectory $directory,
        private readonly CurrentSchool $current,
    ) {}

    /**
     * The person has just proved this identifier. Finds or creates its user, then binds every matching
     * record, one school at a time. Must be called outside any transaction (it switches school).
     *
     * @throws SchoolSwitchInTransaction
     */
    public function onVerified(Identifier $id): User
    {
        // Refuse before any write: with no matches no switch would happen, and the guard would never fire.
        $this->current->assertCanSwitch('bind logins for');

        $matches = $this->directory->matches($id);
        $user = $this->userFor($id, $matches);

        $bySchool = [];
        foreach ($matches as $match) {
            $bySchool[$match['school_id']][] = $match;
        }

        foreach ($bySchool as $schoolId => $schoolMatches) {
            $this->inSchool($schoolId, fn () => DB::transaction(function () use ($schoolMatches, $user, $id): void {
                foreach ($schoolMatches as $match) {
                    // The matches are a snapshot: the school may have changed, archived or disabled the record
                    // since. Re-check it under a share lock, so a save in flight finishes first (and its
                    // contactChanged then sees this binding) or waits for this one.
                    if ($this->stillCarries($match['kind'], $match['subject_id'], $id)) {
                        $this->bind($user->id, $match['kind'], $match['subject_id'], $id->type);
                    }
                }
            }));
        }

        $user->forceFill(['last_login_at' => now()])->save();

        return $user;
    }

    /**
     * A school saved a record's contacts (values already normalised; null when empty). Runs in the current
     * school and the caller's transaction (call it after saving the record). Brings the record's bindings in
     * line with its contacts: a binding stays only while its matched value is still the record's value and a
     * verified identifier of that user; such a value with no binding yet gets one. Returns nothing and throws
     * nothing that depends on other schools, so the school learns nothing.
     *
     * $oldEmail and $oldPhone are deliberately unused: they stay in the signature the callers (SaveStaff,
     * SaveGuardian, SaveStudent) were specified with, but reconciliation works from current state (the
     * stored record and the verified identifiers), so a wrong or missing old value cannot leave a stale
     * binding behind.
     */
    public function contactChanged(SubjectKind $kind, string $subjectId, ?string $oldEmail, ?string $oldPhone, ?string $newEmail, ?string $newPhone): void
    {
        $this->current->require();

        $stored = $this->loginRecord($kind, $subjectId);

        if ($stored === null) {
            $this->subjectRemoved($kind, $subjectId);

            return;
        }

        $owners = [];
        foreach ([[IdentifierType::Email, self::blankToNull($newEmail)], [IdentifierType::Phone, self::blankToNull($newPhone)]] as [$type, $value]) {
            // Only a value the record really carries can bind; a caller passing anything else binds nothing.
            $onRecord = $value !== null && $value === ($stored[$type->value] ?? null);
            $owners[$type->value] = $onRecord ? $this->verifiedOwnerId($type, $value) : null;
        }

        foreach ($owners as $type => $ownerId) {
            DB::table('school_logins')
                ->where($kind->column(), $subjectId)
                ->where('matched_on', $type)
                ->when($ownerId !== null, fn ($query) => $query->where('user_id', '<>', $ownerId))
                ->delete();
        }

        foreach ($owners as $type => $ownerId) {
            if ($ownerId !== null) {
                $this->bind($ownerId, $kind, $subjectId, IdentifierType::from($type));
            }
        }
    }

    /** The record is gone for login purposes (staff archived, student left): drop every binding to it. */
    public function subjectRemoved(SubjectKind $kind, string $subjectId): void
    {
        $this->current->require();

        DB::table('school_logins')->where($kind->column(), $subjectId)->delete();
    }

    /**
     * The user's bindings in the current school that still hold, in id order. A school_logins row counts only
     * while its record is login-eligible (LoginRecords) and the contact it was matched on is still the record's
     * value and a verified identifier of this user. A stale row (the record was changed by a write that did not
     * reconcile it) therefore grants nothing, whoever wrote the record. The only reader of school_logins for
     * access decisions.
     *
     * @return list<array{kind: SubjectKind, subject_id: string}>
     */
    public function liveBindings(User $user): array
    {
        $this->current->require();

        $verified = [];
        foreach (UserIdentifier::query()->where('user_id', $user->id)->whereNotNull('verified_at')->get() as $identifier) {
            $verified[$identifier->type->value][$identifier->value] = true;
        }

        if ($verified === []) {
            return [];
        }

        $rows = DB::table('school_logins')->where('user_id', $user->id)->orderBy('id')->get();
        $live = [];

        foreach ($rows as $row) {
            $kind = SubjectKind::tryFrom(is_string($row->subject_kind ?? null) ? $row->subject_kind : '');
            $matchedOn = IdentifierType::tryFrom(is_string($row->matched_on ?? null) ? $row->matched_on : '');
            $subjectId = $kind === null ? null : ($row->{$kind->column()} ?? null);

            if ($kind === null || $matchedOn === null || ! is_string($subjectId)) {
                continue;
            }

            $contact = $this->loginRecord($kind, $subjectId)[$matchedOn->value] ?? null;

            if ($contact !== null && isset($verified[$matchedOn->value][$contact])) {
                $live[] = ['kind' => $kind, 'subject_id' => $subjectId];
            }
        }

        return $live;
    }

    /**
     * @param  list<array{school_id: string, kind: SubjectKind, subject_id: string}>  $matches
     */
    private function userFor(Identifier $id, array $matches): User
    {
        $existing = $this->verifiedOwner($id->type, $id->value);

        if ($existing !== null) {
            return $existing;
        }

        // display_name is required; with no match (or a nameless one) the identifier stands in.
        $name = $matches === [] ? '' : $this->nameOf($matches[0]);
        $name = $name === '' ? $id->value : $name;

        try {
            return DB::transaction(function () use ($id, $name): User {
                // An unproved claim gives way to the person who just proved it: they never become the claimant.
                UserIdentifier::query()->where('type', $id->type)->where('value', $id->value)->whereNull('verified_at')->delete();

                $user = User::query()->create(['display_name' => $name]);
                $user->identifiers()->create(['type' => $id->type, 'value' => $id->value, 'verified_at' => now()]);

                return $user;
            });
        } catch (UniqueConstraintViolationException $e) {
            // A concurrent verification of the same identifier created it first.
            return $this->verifiedOwner($id->type, $id->value) ?? throw $e;
        }
    }

    private function verifiedOwner(IdentifierType $type, string $value): ?User
    {
        $userId = $this->verifiedOwnerId($type, $value);

        return $userId === null ? null : User::query()->find($userId);
    }

    private function verifiedOwnerId(IdentifierType $type, string $value): ?string
    {
        $userId = UserIdentifier::query()
            ->where('type', $type)
            ->where('value', $value)
            ->whereNotNull('verified_at')
            ->value('user_id');

        return is_string($userId) ? $userId : null;
    }

    /**
     * The matched record's name, read inside its own school under RLS.
     *
     * @param  array{school_id: string, kind: SubjectKind, subject_id: string}  $match
     */
    private function nameOf(array $match): string
    {
        $row = $this->inSchool($match['school_id'], fn (): ?object => DB::table($match['kind']->table())
            ->where('id', $match['subject_id'])
            ->selectRaw($match['kind'] === SubjectKind::Student ? "first_name || ' ' || last_name as name" : 'name')
            ->first());
        $name = $row->name ?? null;

        return is_string($name) ? trim($name) : '';
    }

    /** In the current school, the record still takes part in login matching and still carries the identifier. Locks it FOR SHARE. */
    private function stillCarries(SubjectKind $kind, string $subjectId, Identifier $id): bool
    {
        return $this->loginRecords($kind, $subjectId)
            ->where($id->type === IdentifierType::Email ? 'email' : 'phone', $id->value)
            ->sharedLock()
            ->first(['id']) !== null;
    }

    /**
     * The record's stored contacts, if it exists in the current school and takes part in login matching.
     *
     * @return array{email: string|null, phone: string|null}|null
     */
    private function loginRecord(SubjectKind $kind, string $subjectId): ?array
    {
        $row = $this->loginRecords($kind, $subjectId)->first(['email', 'phone']);

        if ($row === null) {
            return null;
        }

        return [
            'email' => is_string($row->email ?? null) ? $row->email : null,
            'phone' => is_string($row->phone ?? null) ? $row->phone : null,
        ];
    }

    /** The record, only if it is login-eligible (LoginRecords). */
    private function loginRecords(SubjectKind $kind, string $subjectId): Builder
    {
        return LoginRecords::eligible($kind)->where('id', $subjectId);
    }

    /** Idempotent: a repeat or concurrent bind of the same record and user does nothing. */
    private function bind(string $userId, SubjectKind $kind, string $subjectId, IdentifierType $matchedOn): void
    {
        $column = $kind->column();
        $now = now();

        DB::insert(
            "insert into school_logins (id, school_id, user_id, subject_kind, {$column}, matched_on, bound_at, created_at, updated_at)
             values (?, ?, ?, ?, ?, ?, ?, ?, ?)
             on conflict (school_id, {$column}, user_id) where {$column} is not null do nothing",
            [(string) Str::uuid7(), $this->current->require()->id, $userId, $kind->value, $subjectId, $matchedOn->value, $now, $now, $now],
        );
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn|null null when the school no longer exists
     */
    private function inSchool(string $schoolId, callable $callback): mixed
    {
        $school = School::query()->find($schoolId);

        return $school === null ? null : $this->current->run($school, fn () => $callback());
    }

    private static function blankToNull(?string $value): ?string
    {
        return $value === null || $value === '' ? null : $value;
    }
}
