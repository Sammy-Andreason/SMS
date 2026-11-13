<?php

declare(strict_types=1);

namespace App\Platform\Identity;

use App\Platform\Identity\Models\User;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * For the sign-in notices: the *other* contact on the records a user is bound to, that is, the one the
 * binding was not matched on. It reads only the bound records themselves, one active school at a time under
 * RLS, so nobody else's contact (a co-guardian's, say) can ever come back.
 */
final readonly class BoundRecordContacts
{
    public function __construct(private ContactDirectory $directory, private CurrentSchool $current) {}

    /**
     * Must be called with no school set and outside a transaction (a platform job).
     *
     * @param  list<SubjectKind>  $kinds  the kinds of record to read
     * @return list<array{0: IdentifierType, 1: string}> in school, kind and record order; may repeat a contact
     */
    public function others(User $user, array $kinds): array
    {
        $schoolIds = [];

        foreach ($this->directory->schoolsFor($user) as $row) {
            if (in_array($row['kind'], $kinds, true)) {
                $schoolIds[$row['school_id']] = true;
            }
        }

        $contacts = [];

        foreach (School::query()->whereKey(array_keys($schoolIds))->orderBy('id')->get() as $school) {
            foreach ($kinds as $kind) {
                array_push($contacts, ...$this->current->run($school, fn (): array => $this->inCurrentSchool($user->id, $kind)));
            }
        }

        return $contacts;
    }

    /**
     * @return list<array{0: IdentifierType, 1: string}>
     */
    private function inCurrentSchool(string $userId, SubjectKind $kind): array
    {
        $table = $kind->table();

        $rows = DB::table('school_logins')
            ->join($table, function (JoinClause $join) use ($table, $kind): void {
                $join->on("{$table}.id", '=', 'school_logins.'.$kind->column())->on("{$table}.school_id", '=', 'school_logins.school_id');
            })
            ->where('school_logins.user_id', $userId)
            ->where('school_logins.subject_kind', $kind->value)
            ->orderBy("{$table}.id")
            ->get(['school_logins.matched_on', "{$table}.email", "{$table}.phone"]);

        $contacts = [];

        foreach ($rows as $row) {
            $other = ($row->matched_on ?? null) === IdentifierType::Email->value ? IdentifierType::Phone : IdentifierType::Email;
            $value = $row->{$other->value} ?? null;

            if (is_string($value) && $value !== '') {
                $contacts[] = [$other, $value];
            }
        }

        return $contacts;
    }
}
