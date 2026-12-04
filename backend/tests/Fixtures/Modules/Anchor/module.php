<?php

declare(strict_types=1);

use Tests\Fixtures\Modules\Anchor\AnchorServiceProvider;
use Tests\Fixtures\Ui\FixturePartyLabel;

// A switchable fixture module that Annex requires (as fees requires the ledger). Its setup permission is the
// accountant's, as Books setup's is. Loaded only by Fixtures::enableSwitchableModules().
return [
    'key' => 'anchor',
    'tier' => 'feature',
    'dependsOn' => [],
    'permissions' => [
        'anchor.setup.manage' => 'anchor.setup.manage',
    ],
    'roleGrants' => [
        'accountant' => ['anchor.setup.manage'],
    ],
    'nav' => [],
    'switch' => ['requires' => [], 'setupPermission' => 'anchor.setup.manage'],
    // Names suppliers while it is on (PartyLabelsTest).
    'partyLabels' => [FixturePartyLabel::class],
    'provider' => AnchorServiceProvider::class,
];
