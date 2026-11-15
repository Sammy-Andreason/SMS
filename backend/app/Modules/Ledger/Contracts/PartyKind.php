<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Contracts;

/**
 * The kind of party a control account's lines carry (a student on Fees receivable). Allowed only on a control
 * account (CHECK ledger_accounts_party_kind_on_control).
 */
enum PartyKind: string
{
    case Student = 'student';
    case Supplier = 'supplier';
    case Staff = 'staff';
}
