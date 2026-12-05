<?php

declare(strict_types=1);

namespace App\Modules\Payables\Actions;

use App\Modules\Payables\PayablesPermission;
use App\Modules\Payables\Support\PayablesReady;
use App\Platform\Authorization\AccessContext;
use App\Platform\Http\FieldError;
use App\Platform\Settings\Actions\SwitchModule;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Payables' start page, as the accountant confirms it: switches Payables on if it was never switched
 * (SwitchModule::switchOnAtSetup, R2). Already on, nothing changes; switched off by the school admin, it stays off
 * for them to switch back on (the page then says so). Needs payables.supplier.manage. Refused, first, while Books
 * setup is not complete (`form`, `payables.start.books_not_set_up`); then as SwitchModule refuses, with PayablesReady's
 * refusal on `module` (a mapping that resolves to no live account, `payables.start.mapping_missing`).
 */
final readonly class SwitchPayablesOn
{
    public function __construct(private CurrentSchool $current, private PayablesReady $ready, private SwitchModule $switchModule) {}

    public function handle(): void
    {
        $this->current->require();
        AccessContext::require(PayablesPermission::SUPPLIER);

        if (! $this->ready->booksComplete()) {
            throw new FieldError('form', 'payables.start.books_not_set_up');
        }

        $this->switchModule->switchOnAtSetup('payables');
    }
}
