<?php

declare(strict_types=1);

namespace App\Modules\Website;

/** The Website permission (module.php registers it). */
final class WebsitePermission
{
    /** Keeping the school's public website and switching it on: the principal's and the school admin's. */
    public const string MANAGE = 'website.manage';
}
