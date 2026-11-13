<?php

declare(strict_types=1);

namespace App\Platform\Authorization;

/**
 * The fixed roles (PRD). Code checks permissions, never roles: each module maps roles to permissions in its
 * manifest (PermissionRegistry). A role in a school comes from a binding (SchoolAccess), never from the user.
 */
enum Role: string
{
    case SchoolAdmin = 'school_admin';
    case Principal = 'principal';
    case Accountant = 'accountant';
    case Facilitator = 'facilitator';
    case Librarian = 'librarian';
    case Parent = 'parent';
    case Student = 'student';
    case Support = 'support';

    /** Held through a staff_roles row. Parent and Student come from their records; Support from a support grant. */
    public function isStaff(): bool
    {
        return match ($this) {
            self::SchoolAdmin, self::Principal, self::Accountant, self::Facilitator, self::Librarian => true,
            self::Parent, self::Student, self::Support => false,
        };
    }

    /**
     * The roles a staff_roles row may hold (the staff_roles.role CHECK is built from this).
     *
     * @return list<self>
     */
    public static function staff(): array
    {
        return array_values(array_filter(self::cases(), fn (self $role): bool => $role->isStaff()));
    }
}
