<?php

declare(strict_types=1);

namespace App\Platform\Ui;

use App\Platform\Authorization\AccessContext;
use App\Platform\Modules\ModuleList;
use App\Platform\Settings\SchoolModules;
use App\Platform\Tenancy\Models\School;

/**
 * The links People's student page shows to other modules' pages about the student (manifest `studentLinks`; Fees'
 * student fees page, plan note): one per entry of a module that is on in the current school (SchoolModules::isOn,
 * as Navigation asks it: a module without a switch is always on) whose permission $access holds, in module order.
 * Each module is asked once. People names no module: it renders these.
 */
final readonly class StudentLinks
{
    public function __construct(private ModuleList $modules, private SchoolModules $schoolModules) {}

    /**
     * @return list<array{label: string, url: string}>
     */
    public function for(AccessContext $access, School $school, string $studentId): array
    {
        $links = [];
        foreach ($this->modules->all as $manifest) {
            if ($manifest->studentLinks === [] || ! $this->schoolModules->isOn($manifest->key)) {
                continue;
            }
            foreach ($manifest->studentLinks as $link) {
                if ($access->can($link['permission'])) {
                    $links[] = [
                        'label' => (string) __($link['labelKey']),
                        'url' => route($link['route'], ['school' => $school, 'student' => $studentId]),
                    ];
                }
            }
        }

        return $links;
    }
}
