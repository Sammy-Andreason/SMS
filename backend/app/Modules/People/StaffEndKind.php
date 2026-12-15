<?php

declare(strict_types=1);

namespace App\Modules\People;

/**
 * Which of a staff member's end dates a reminder is about (P5, T13): the staff column it reads and the notification
 * type the principals get.
 */
enum StaffEndKind: string
{
    case Contract = 'contract';
    case Probation = 'probation';

    /** The `staff` date column. */
    public function column(): string
    {
        return $this->value.'_ends_on';
    }

    /** The registered notification type (module.php). */
    public function notificationType(): string
    {
        return 'people.staff_'.$this->value.'_ending';
    }
}
