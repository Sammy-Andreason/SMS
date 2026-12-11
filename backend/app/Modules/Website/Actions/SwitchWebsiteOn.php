<?php

declare(strict_types=1);

namespace App\Modules\Website\Actions;

use App\Modules\Website\Queries\WebsiteContent;
use App\Modules\Website\WebsitePermission;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Settings\Actions\SwitchModule;
use App\Platform\Tenancy\CurrentSchool;

/**
 * The Website start page, as a holder of website.manage confirms it: switches the website on if it was never switched
 * (SwitchModule::switchOnAtSetup, R2) and, while the website holds nothing (WebsiteContent::isEmpty), loads the
 * starting content (LoadStartingContent, W12), in one transaction: a refused load leaves the website off. Already on,
 * nothing changes (the start page offers the load on its own); switched off by the school admin, it stays off for them
 * to switch back on.
 */
final readonly class SwitchWebsiteOn
{
    public function __construct(
        private CurrentSchool $current,
        private SwitchModule $switchModule,
        private WebsiteContent $content,
        private LoadStartingContent $loadStartingContent,
    ) {}

    public function handle(): void
    {
        $this->current->require();
        AccessContext::require(WebsitePermission::MANAGE);

        Transactions::run(function (): void {
            if ($this->switchModule->switchOnAtSetup('website') && $this->content->isEmpty()) {
                $this->loadStartingContent->handle();
            }
        });
    }
}
