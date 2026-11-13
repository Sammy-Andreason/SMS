<?php

declare(strict_types=1);

namespace App\Modules\School\Contracts;

/**
 * The staff a section's class facilitator can be chosen from, and their names, answered by the module that keeps
 * staff (People binds it). Both read the current school only, through its scoped models.
 */
interface ClassFacilitators
{
    /**
     * The current school's staff who are not archived, by name.
     *
     * @return array<string, string> staff id => name
     */
    public function choosable(): array;

    /** Whether the staff member is one of choosable(): the current school's, and not archived. */
    public function isChoosable(string $staffId): bool;

    /**
     * The names of these staff of the current school, archived or not (ids it does not know are left out).
     *
     * @param  list<string>  $staffIds
     * @return array<string, string> staff id => name
     */
    public function namesOf(array $staffIds): array;
}
