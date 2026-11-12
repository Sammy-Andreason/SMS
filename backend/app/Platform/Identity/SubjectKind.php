<?php

declare(strict_types=1);

namespace App\Platform\Identity;

/** The kind of school record a login is bound to. Each maps to a People table and a school_logins column. */
enum SubjectKind: string
{
    case Staff = 'staff';
    case Guardian = 'guardian';
    case Student = 'student';

    public function table(): string
    {
        return match ($this) {
            self::Staff => 'staff',
            self::Guardian => 'guardians',
            self::Student => 'students',
        };
    }

    /** The school_logins column holding the record's id. */
    public function column(): string
    {
        return match ($this) {
            self::Staff => 'staff_id',
            self::Guardian => 'guardian_id',
            self::Student => 'student_id',
        };
    }
}
