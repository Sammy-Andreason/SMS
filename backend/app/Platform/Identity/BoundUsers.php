<?php

declare(strict_types=1);

namespace App\Platform\Identity;

use App\Platform\Identity\Models\SchoolLogin;

/**
 * The users bound to one school record (S49): the one reader of school_logins for notices. In the current school
 * only (row-level security). The Notifier asks it whom to push to; People's Audiences asks whether a student has a
 * login. It answers user ids, never a contact, and nothing a school screen shows.
 *
 * Bound, not necessarily allowed (Phase A M3, S171): it reads the school_logins rows as stored, not
 * IdentityBinder::liveBindings, so a row whose record is no longer login-eligible or whose contact changed still
 * counts until the binding is refreshed. Such a user gets at most the generic push (type, school id, record id; no
 * text). Callers pick recipients through People's Audiences (current links only), never by asking this class who
 * may read a record.
 */
final class BoundUsers
{
    /**
     * The users bound to the $kind record $recordId in the current school, by user id.
     *
     * @return list<string>
     */
    public function of(SubjectKind $kind, string $recordId): array
    {
        /** @var list<string> $ids */
        $ids = SchoolLogin::query()
            ->where('subject_kind', $kind->value)
            ->where($kind->column(), $recordId)
            ->orderBy('user_id')
            ->distinct()
            ->pluck('user_id')
            ->all();

        return $ids;
    }

    /** Whether any user is bound to the $kind record $recordId in the current school. */
    public function has(SubjectKind $kind, string $recordId): bool
    {
        return SchoolLogin::query()
            ->where('subject_kind', $kind->value)
            ->where($kind->column(), $recordId)
            ->exists();
    }
}
