<?php

declare(strict_types=1);

namespace App\Modules\School\Actions;

use App\Modules\School\Contracts\SectionsForward;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClass;
use App\Modules\School\Models\Section;
use App\Modules\School\SectionStatus;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Support\Facades\DB;

/**
 * Creates in $to each (class, name) section of $from that it does not have yet, in one transaction, copying the
 * class facilitator as it is. Sections of archived classes are skipped, and voided sections count on neither side:
 * one in $from is not copied, one in $to does not stop the copy. Returns how many were created.
 */
final readonly class CopySectionsForward implements SectionsForward
{
    public function __construct(private CurrentSchool $current) {}

    public function handle(AcademicYear $from, AcademicYear $to): int
    {
        $this->current->require();

        return DB::transaction(function () use ($from, $to): int {
            $archived = SchoolClass::query()->whereNotNull('archived_at')->pluck('id')->all();

            $existing = [];
            foreach (Section::query()->where('academic_year_id', $to->id)->where('status', SectionStatus::Active)->get() as $section) {
                $existing[$section->class_id."\0".$section->name] = true;
            }

            $created = 0;
            foreach (Section::query()->where('academic_year_id', $from->id)->where('status', SectionStatus::Active)->orderBy('created_at')->orderBy('id')->get() as $section) {
                if (in_array($section->class_id, $archived, true) || isset($existing[$section->class_id."\0".$section->name])) {
                    continue;
                }

                Section::query()->create([
                    'academic_year_id' => $to->id,
                    'class_id' => $section->class_id,
                    'name' => $section->name,
                    'class_facilitator_staff_id' => $section->class_facilitator_staff_id,
                ]);
                $created++;
            }

            return $created;
        });
    }
}
