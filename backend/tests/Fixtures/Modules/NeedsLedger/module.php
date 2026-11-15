<?php

declare(strict_types=1);

use App\Modules\Ledger\Support\BooksReady;
use Tests\Fixtures\Modules\NeedsLedger\NeedsLedgerServiceProvider;

// A switchable fixture module that needs the real ledger, as Fees will (plan note N1): it requires `ledger` on, and
// is not ready until Books setup is complete (the ledger's own BooksReady, which asks Ledger\Contracts\BooksSetup,
// as FeesReady will). Loaded only by Fixtures::enableNeedsLedger().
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
        'readiness' => BooksReady::class,
    ],
    'provider' => NeedsLedgerServiceProvider::class,
];
