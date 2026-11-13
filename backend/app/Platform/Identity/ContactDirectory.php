<?php

declare(strict_types=1);

namespace App\Platform\Identity;

use App\Platform\Identity\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The only caller of the identity definer functions (ARCHITECTURE 2.4, path 2): the one place that reads
 * contacts across schools. What it returns never goes to a school.
 */
final class ContactDirectory
{
    /** Is this a contact on a login-eligible record of any active school? (Should a code be sent?) */
    public function isKnown(Identifier $id): bool
    {
        return DB::scalar('select identity_contact_known(?, ?)', [$id->type->value, $id->value]) === true;
    }

    /**
     * Every login-enabled record carrying this contact, ordered by school, kind and id.
     *
     * @return list<array{school_id: string, kind: SubjectKind, subject_id: string}>
     */
    public function matches(Identifier $id): array
    {
        $matches = [];

        foreach (DB::select('select school_id, subject_kind, subject_id from identity_matches_for_contact(?, ?)', [$id->type->value, $id->value]) as $row) {
            $matches[] = [
                'school_id' => self::string($row, 'school_id'),
                'kind' => SubjectKind::from(self::string($row, 'subject_kind')),
                'subject_id' => self::string($row, 'subject_id'),
            ];
        }

        return $matches;
    }

    /**
     * The active schools the user is bound in, one row per school and kind.
     *
     * @return list<array{school_id: string, kind: SubjectKind}>
     */
    public function schoolsFor(User $user): array
    {
        $schools = [];

        foreach (DB::select('select school_id, subject_kind from identity_schools_for_user(?)', [$user->id]) as $row) {
            $schools[] = [
                'school_id' => self::string($row, 'school_id'),
                'kind' => SubjectKind::from(self::string($row, 'subject_kind')),
            ];
        }

        return $schools;
    }

    private static function string(mixed $row, string $column): string
    {
        $value = is_object($row) ? ($row->{$column} ?? null) : null;

        return is_string($value) ? $value : throw new \UnexpectedValueException("Identity lookup returned no {$column}.");
    }
}
