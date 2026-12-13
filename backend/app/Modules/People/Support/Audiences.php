<?php

declare(strict_types=1);

namespace App\Modules\People\Support;

use App\Modules\People\Models\GuardianStudent;
use App\Modules\People\Models\Staff;
use App\Platform\Authorization\Role;
use App\Platform\Authorization\SchoolRoles;
use App\Platform\Identity\BoundUsers;
use App\Platform\Identity\SubjectKind;
use App\Platform\Notifications\Contracts\Audiences as AudiencesContract;
use App\Platform\Notifications\Recipient;
use Illuminate\Database\Eloquent\Builder;

/** People's answer to the Notifier's "whom to tell" (S13), in the current school. */
final readonly class Audiences implements AudiencesContract
{
    public function __construct(private BoundUsers $bound, private SchoolRoles $roles) {}

    public function familyOf(string $studentId): array
    {
        $family = [];
        foreach (GuardianStudent::query()->current()->where('student_id', $studentId)->with('guardian')->get() as $link) {
            if ($link->guardian !== null) {
                $family[] = [$link->is_primary, $link->guardian];
            }
        }

        // The primary guardian first, then the others by name.
        usort($family, fn (array $a, array $b): int => [$b[0], $a[1]->name, $a[1]->id] <=> [$a[0], $b[1]->name, $b[1]->id]);

        $recipients = array_map(fn (array $row): Recipient => new Recipient(SubjectKind::Guardian->value, $row[1]->id, email: $row[1]->email), $family);

        // The student only with a login: the inbox and push are read in the app. No email (S113).
        if ($this->bound->has(SubjectKind::Student, $studentId)) {
            $recipients[] = new Recipient(SubjectKind::Student->value, $studentId);
        }

        return $recipients;
    }

    public function staff(string $staffId): ?Recipient
    {
        $staff = Staff::query()->active()->find($staffId);

        return $staff === null ? null : self::recipient($staff);
    }

    public function principals(): array
    {
        $principal = $this->roles->builtIn(Role::Principal)->id;

        $staff = Staff::query()->active()
            ->whereHas('roles', fn (Builder $roles): Builder => $roles->where('role_id', $principal))
            ->orderBy('name')->orderBy('id')
            ->get()
            ->all();

        return array_values(array_map(self::recipient(...), $staff));
    }

    private static function recipient(Staff $staff): Recipient
    {
        return new Recipient(SubjectKind::Staff->value, $staff->id, email: $staff->email);
    }
}
