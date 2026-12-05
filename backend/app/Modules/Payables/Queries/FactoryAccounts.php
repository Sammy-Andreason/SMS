<?php

declare(strict_types=1);

namespace App\Modules\Payables\Queries;

use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * An account for Payables' own model factories (BillLineFactory), which may reach the ledger only through its contracts
 * and no contract makes an account: a postable expense account of the current school, written as one row. Tests only;
 * the screens and Actions take the school's chart (ChartAccounts).
 */
final class FactoryAccounts
{
    /** A new postable expense account of the current school, its id. */
    public static function expense(): string
    {
        $id = (string) Str::uuid7();
        DB::table('ledger_accounts')->insert([
            'id' => $id,
            'school_id' => app(CurrentSchool::class)->require()->id,
            'code' => '59'.Str::upper(Str::random(6)),
            'name' => 'Supplies',
            'type' => 'expense',
            'is_postable' => true,
            'is_control' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }
}
