<?php

declare(strict_types=1);

namespace App\Modules\People\Support;

use App\Modules\People\Models\Staff;
use App\Modules\School\Contracts\ClassFacilitators;
use Illuminate\Support\Str;

/** People's answer to School's ClassFacilitators: the current school's staff records (the school scope applies). */
final class FacilitatorsFromStaff implements ClassFacilitators
{
    public function choosable(): array
    {
        /** @var array<string, string> */
        return Staff::query()->whereNull('archived_at')->orderBy('name')->orderBy('id')->pluck('name', 'id')->all();
    }

    public function isChoosable(string $staffId): bool
    {
        return Str::isUuid($staffId) && Staff::query()->whereKey($staffId)->whereNull('archived_at')->exists();
    }

    public function namesOf(array $staffIds): array
    {
        $ids = array_values(array_filter($staffIds, fn (string $id): bool => Str::isUuid($id)));

        if ($ids === []) {
            return [];
        }

        /** @var array<string, string> */
        return Staff::query()->whereKey($ids)->pluck('name', 'id')->all();
    }
}
