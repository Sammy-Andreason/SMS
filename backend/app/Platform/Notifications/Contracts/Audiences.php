<?php

declare(strict_types=1);

namespace App\Platform\Notifications\Contracts;

use App\Platform\Notifications\Recipient;

/**
 * Whom to tell (S13; ARCHITECTURE 8.3: "guardians of this student and the student if they have a login" is one
 * function). In the current school, current links only. Bound by People.
 */
interface Audiences
{
    /**
     * Every guardian with a current link to the student (kind `guardian`, with their email), primary first, then by
     * name; then the student (kind `student`, no contact) when a login is bound to them.
     *
     * @return list<Recipient>
     */
    public function familyOf(string $studentId): array;

    /** The staff member (kind `staff`, with their email), or null when archived or not of this school. */
    public function staff(string $staffId): ?Recipient;

    /**
     * The not-archived holders of the built-in principal role (kind `staff`), by name.
     *
     * @return list<Recipient>
     */
    public function principals(): array;
}
