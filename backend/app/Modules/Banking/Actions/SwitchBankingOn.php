<?php

declare(strict_types=1);

namespace App\Modules\Banking\Actions;

use App\Modules\Banking\BankingPermission;
use App\Modules\Banking\Support\BankingReady;
use App\Platform\Authorization\AccessContext;
use App\Platform\Http\FieldError;
use App\Platform\Settings\Actions\SwitchModule;
use App\Platform\Settings\SchoolModules;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Banking's start page, as the accountant confirms it (as Payables' SwitchPayablesOn): switches Banking on if it was
 * never switched (SwitchModule::switchOnAtSetup, R2), then makes the details row of every bank of the chart
 * (EnsureBankAccounts, plan M12). Already on, nothing changes but the rows; switched off by the school admin, it stays
 * off for them to switch back on. Needs banking.account.manage. Refused, first, while Books setup is not complete
 * (`form`, `banking.start.books_not_set_up`); then as SwitchModule refuses, with BankingReady's refusal on `module`
 * (`banking.start.mapping_missing`).
 */
final readonly class SwitchBankingOn
{
    public function __construct(
        private CurrentSchool $current,
        private BankingReady $ready,
        private SwitchModule $switchModule,
        private SchoolModules $modules,
        private EnsureBankAccounts $ensure,
    ) {}

    public function handle(): void
    {
        $this->current->require();
        AccessContext::require(BankingPermission::ACCOUNT);

        // Asked here, not left to BankingReady: before Books setup the ledger is off, and SwitchModule refuses a module
        // whose required module is off (`settings.module.requires`) before it asks the readiness, which would hide why.
        if (! $this->ready->booksComplete()) {
            throw new FieldError('form', 'banking.start.books_not_set_up');
        }

        $this->switchModule->switchOnAtSetup('banking');
        if ($this->modules->isOn('banking')) {
            $this->ensure->handle();
        }
    }
}
