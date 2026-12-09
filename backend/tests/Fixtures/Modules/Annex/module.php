<?php

declare(strict_types=1);

use App\Platform\Numbering\NumberFormat;
use Tests\Fixtures\Modules\Annex\AnnexReadiness;
use Tests\Fixtures\Modules\Annex\AnnexServiceProvider;

// A switchable fixture module that requires Anchor and whose readiness refuses until `annex.ready` is saved (as
// fees needs the ledger on and Books setup complete). Its start route (annex.start) is the page that switches it
// on, so it is the one route without `module:annex`. Loaded only by Fixtures::enableSwitchableModules().
return [
    'key' => 'annex',
    'tier' => 'feature',
    'dependsOn' => ['anchor'],
    'permissions' => [
        'annex.view' => 'annex.view',
        'annex.setup.manage' => 'annex.setup.manage',
    ],
    'roleGrants' => [
        'school_admin' => ['annex.view'],
        'accountant' => ['annex.view', 'annex.setup.manage'],
    ],
    'nav' => [
        ['group' => 'school', 'route' => 'annex.things', 'labelKey' => 'annex.nav.things', 'icon' => 'list', 'permission' => 'annex.view'],
    ],
    'settings' => [
        'annex.ready' => ['type' => 'bool', 'default' => false],
        'annex.fee_cap' => ['type' => 'money', 'default' => 1_400_000],
        // Not set until a school sets it (as the ledger's switch-over date until Books setup).
        'annex.starts_on' => ['type' => 'date', 'default' => null, 'nullable' => true],
        'annex.seat_cap' => ['type' => 'int', 'default' => null, 'nullable' => true],
        'annex.top_up' => ['type' => 'money', 'default' => null, 'nullable' => true],
        // Saved once and then kept (as the ledger's switch-over date).
        'annex.opened_on' => ['type' => 'date', 'default' => null, 'nullable' => true, 'writeOnce' => true],
        // A document number pattern (as fees.receipt.format): only one NumberFormat can apply may be saved.
        'annex.receipt_format' => ['type' => 'string', 'default' => 'ANX-{FY}-{0000}', 'rules' => ['required', NumberFormat::rule('FY')]],
    ],
    'switch' => [
        'requires' => ['anchor'],
        'setupPermission' => 'annex.setup.manage',
        'readiness' => AnnexReadiness::class,
        'startRoute' => 'annex.start',
    ],
    'provider' => AnnexServiceProvider::class,
];
