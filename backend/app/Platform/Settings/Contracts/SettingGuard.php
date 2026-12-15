<?php

declare(strict_types=1);

namespace App\Platform\Settings\Contracts;

use App\Platform\Http\FieldError;
use App\Platform\Settings\Settings;

/**
 * A module's own check of its settings taken together (pilot plan N2: Payables keeps the principal's limit above the
 * approval limit), named in its manifest (`settingGuards`) and resolved from the container in the current school.
 * SaveSetting::many() calls it inside its transaction, under Settings::lockWrites() and after the write-once check,
 * before anything is written, for every caller (a screen, a seeder, a test), whenever a save changes one of the
 * module's settings. A refusal throws FieldError named by a setting key, and nothing of the save is written.
 */
interface SettingGuard
{
    /**
     * @param  array<string, mixed>  $values  the module's settings this save changes, setting key => new value; a setting
     *                                        not in it keeps what is stored, read with $settings->fresh($key)
     *
     * @throws FieldError
     */
    public function check(array $values, Settings $settings): void;
}
