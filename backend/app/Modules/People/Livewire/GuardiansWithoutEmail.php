<?php

declare(strict_types=1);

namespace App\Modules\People\Livewire;

use App\Modules\People\Models\Student;
use App\Modules\People\Queries\GuardiansWithoutEmail as Query;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\Table\WithPages;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * `/people/guardians/no-email`: "Parents with no email" (Stage 2 Part 1, A4). Every parent needs an email to sign
 * in to the app; this lists the school's parents stored without one who have a current child, with their mobile
 * and each child linked to the Parents tab of the child's record, where the email is added. A page of
 * PER_PAGE at a time. people.student.manage, checked on every request.
 */
#[Layout('ui::layouts.school')]
class GuardiansWithoutEmail extends Component
{
    use RequiresPermission, WithPages;

    public const int PER_PAGE = 25;

    public function boot(): void
    {
        $this->requirePermission('people.student.manage');
    }

    public function render(): View
    {
        $school = app(CurrentSchool::class)->require();
        [$guardians, $more] = $this->pageOfQuery(Query::query(), self::PER_PAGE);

        $rows = [];
        foreach ($guardians as $guardian) {
            $rows[] = [
                'id' => $guardian->id,
                'name' => $guardian->name,
                'phone' => $guardian->phone ?? '',
                'children' => array_values($guardian->students->map(fn (Student $student): array => [
                    'name' => $student->fullName(),
                    'url' => route('people.students.edit', ['school' => $school, 'student' => $student->id, 'tab' => 'parents']),
                ])->all()),
            ];
        }

        return view('people::livewire.guardians-without-email', [
            'rows' => $rows,
            'more' => $more,
        ])->title(__('people.guardians_no_email.title'));
    }
}
