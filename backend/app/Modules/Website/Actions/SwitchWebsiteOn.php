<?php

declare(strict_types=1);

namespace App\Modules\Website\Actions;

use App\Modules\Website\WebsitePermission;
use App\Platform\Authorization\AccessContext;
use App\Platform\Settings\Actions\SwitchModule;
use App\Platform\Tenancy\CurrentSchool;

/**
 * The Website start page, as a holder of website.manage confirms it: switches the website on if it was never switched
 * (SwitchModule::switchOnAtSetup, R2). Already on, nothing changes; switched off by the school admin, it stays off for
 * them to switch back on. W12 adds the starting content's load here.
 */
final readonly class SwitchWebsiteOn
{
    public function __construct(private CurrentSchool $current, private SwitchModule $switchModule) {}

    public function handle(): void
    {
        $this->current->require();
        AccessContext::require(WebsitePermission::MANAGE);

        $this->switchModule->switchOnAtSetup('website');
    }
}
