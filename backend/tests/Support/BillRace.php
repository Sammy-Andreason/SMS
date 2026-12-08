<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Ledger\Actions\ApplyChartTemplate;
use App\Modules\Ledger\Actions\CreateFiscalYear;
use App\Modules\Payables\Models\Supplier;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\User;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * The bill race tests' committed school (RaceConnection; the other side a RaceHolder): the chart and the 2026 books,
 * switched over on 1 November 2026, a supplier, an accountant (Sonam Wangmo, acting), a principal (Karma Choden) and
 * another principal (Dechen Zam, the holder's user). purge() removes everything it committed. The caller sets the clock.
 */
final readonly class BillRace
{
    private function __construct(
        public School $school,
        public User $accountant,
        public User $principal,
        public User $other,
        public Supplier $supplier,
    ) {}

    /** @param  Closure(self): void  $race */
    public static function run(Closure $race): void
    {
        $school = null;
        $users = [];

        try {
            RaceConnection::open();
            $school = School::factory()->create();
            $users = [User::factory()->create(['display_name' => 'Sonam Wangmo']), User::factory()->create(['display_name' => 'Karma Choden']), User::factory()->create(['display_name' => 'Dechen Zam'])];
            app(CurrentSchool::class)->set($school);
            self::actAs($users[0], Role::Accountant);
            app(ApplyChartTemplate::class)->handle();
            app(CreateFiscalYear::class)->handle(CarbonImmutable::parse('2026-01-01'));
            LedgerChart::switchOverOn('2026-11-01');

            $race(new self($school, $users[0], $users[1], $users[2], Bills::supplier()));
        } finally {
            app()->forgetInstance(AccessContext::class);
            while (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            RaceConnection::close(null, fn () => null);
            if ($school instanceof School) {
                self::purge($school);
            }
            foreach ($users as $user) {
                $user->delete();
            }
        }
    }

    /** Signs $user in with $role alone, as a request would. */
    public static function actAs(User $user, Role $role): void
    {
        Auth::guard('web')->setUser($user);
        app()->instance(AccessContext::class, new AccessContext($user->id, [$role], null, [], null, app(PermissionRegistry::class)));
    }

    /** Removes what the race committed for $school: its audit, its payments and bills past their triggers, then the rest. */
    private static function purge(School $school): void
    {
        ActsInSchool::purgeAudit($school);
        $owner = DB::connection('pgsql_owner');
        $owner->transaction(function () use ($owner, $school): void {
            FactPurge::on($owner);
            $owner->select("select set_config('app.school_id', ?, true)", [$school->id]);
            // Banking (F3a): matches before the statement lines they name.
            $owner->table('bank_matches')->delete();
            // Banking (F1, F2): statements and their lines and imports before the bank details they name.
            $owner->table('bank_statement_lines')->delete();
            $owner->table('bank_statement_imports')->delete();
            $owner->table('bank_statements')->delete();
            // Banking (F1): transfers, adjustments and bank details name ledger accounts only.
            $owner->table('money_transfers')->delete();
            $owner->table('bank_adjustments')->delete();
            $owner->table('bank_accounts')->delete();
            // Petty cash (E4): vouchers and counts name accounts and files only.
            $owner->table('cash_counts')->delete();
            $owner->table('petty_cash_vouchers')->delete();
            // Payments (E3) before their bills: their allocations are insert-only, purged under the setting.
            $owner->table('bill_payment_allocations')->delete();
            $owner->table('bill_payments')->delete();
            $owner->statement('alter table bill_lines disable trigger bill_lines_open_bill');
            $owner->table('bill_lines')->delete();
            $owner->statement('alter table bill_lines enable trigger bill_lines_open_bill');
            $owner->table('bills')->delete();
            $owner->table('suppliers')->delete();
        });
        ActsInSchool::purgeFacts($school, ['files', 'journal_draft_lines', 'journal_drafts', 'journal_lines', 'journals', 'document_counters', 'ledger_period_events', 'ledger_account_mappings', 'fiscal_periods', 'fiscal_years', 'ledger_accounts', 'school_settings']);
    }
}
