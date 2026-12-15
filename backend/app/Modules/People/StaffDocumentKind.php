<?php

declare(strict_types=1);

namespace App\Modules\People;

/** What a staff member's document is (P4). */
enum StaffDocumentKind: string
{
    case CidCopy = 'cid_copy';
    case AppointmentLetter = 'appointment_letter';
    case Contract = 'contract';
    case Certificate = 'certificate';
    case Other = 'other';

    public function label(): string
    {
        return __('people.staff.document.kind.'.$this->value);
    }
}
