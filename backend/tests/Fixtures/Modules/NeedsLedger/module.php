<?php

declare(strict_types=1);

use Tests\Fixtures\Modules\NeedsLedger\NeedsLedgerReadiness;
use Tests\Fixtures\Modules\NeedsLedger\NeedsLedgerServiceProvider;

// A switchable fixture module that needs the real ledger, as Fees will (plan note N1): it requires `ledger` on, and
// its own readiness asks Ledger\Contracts\BooksSetup, as FeesReady will. Loaded only by
// Fixtures::enableNeedsLedger().
return [
    'key' => 'needs_ledger',
    'tier' => 'feature',
    'dependsOn' => ['ledger'],
    'permissions' => [
        'needs_ledger.setup.manage' => 'needs_ledger.setup.manage',
    ],
    'roleGrants' => [
        'accountant' => ['needs_ledger.setup.manage'],
    ],
    'nav' => [],
    'switch' => [
        'requires' => ['ledger'],
        'setupPermission' => 'needs_ledger.setup.manage',
        'readiness' => NeedsLedgerReadiness::class,
    ],
    'provider' => NeedsLedgerServiceProvider::class,
];
