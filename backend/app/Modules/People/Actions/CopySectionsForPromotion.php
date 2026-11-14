<?php

declare(strict_types=1);

namespace App\Modules\People\Actions;

use App\Modules\School\Contracts\SectionsForward;
use App\Modules\School\Models\AcademicYear;
use App\Platform\Tenancy\CurrentSchool;
use Carbon\CarbonImmutable;

/**
 * The promotion's copy of $from's sections into $to (School's SectionsForward), only between two years a promotion
 * may run between: $to starts after $from ends and is not closed (FieldError 'to', PromoteYear::checkYears). So a
 * replayed call cannot add sections to a closed year. Returns how many sections were created.
 */
final readonly class CopySectionsForPromotion
{
    public function __construct(private CurrentSchool $current, private SectionsForward $sections) {}

    public function handle(AcademicYear $from, AcademicYear $to): int
    {
        $this->current->require();
        PromoteYear::checkYears($from, $to, CarbonImmutable::parse($to->starts_on->toDateString()));

        return $this->sections->handle($from, $to);
    }
}
