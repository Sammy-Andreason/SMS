<?php

declare(strict_types=1);

namespace App\Modules\People\Actions;

use App\Modules\People\Models\Staff;
use App\Platform\Identity\IdentityBinder;
use App\Platform\Identity\SubjectKind;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Support\Facades\DB;

/**
 * Archives a staff member of the current school (never deletes: their history stays). Their login bindings go
 * in the same transaction, so their next request gets no role here. The school's last active admin cannot be
 * archived (LastSchoolAdmin). Archiving twice keeps the first date.
 */
final readonly class ArchiveStaff
{
    public function __construct(
        private CurrentSchool $current,
        private IdentityBinder $binder,
        private LastSchoolAdmin $lastAdmin,
    ) {}

    public function handle(Staff $staff): Staff
    {
        $this->current->require();

        return DB::transaction(function () use ($staff): Staff {
            $this->lastAdmin->assertNotLast($staff);

            $staff->archived_at ??= now();
            $staff->save();

            $this->binder->subjectRemoved(SubjectKind::Staff, $staff->id);

            return $staff;
        });
    }
}
