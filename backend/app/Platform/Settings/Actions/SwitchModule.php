<?php

declare(strict_types=1);

namespace App\Platform\Settings\Actions;

use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Http\FieldError;
use App\Platform\Modules\ModuleList;
use App\Platform\Modules\ModuleSwitch;
use App\Platform\Settings\Contracts\ModuleReadiness;
use App\Platform\Settings\Models\SchoolModule;
use App\Platform\Settings\SchoolModules;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Switches a switchable module on or off in the current school (ruling R2, plan note N2). Who may:
 *  - `settings.modules.manage` (the school admin) switches any switchable module on and off;
 *  - the module's own `switch.setupPermission` switches it on only while it has no school_modules row (the first
 *    time, at the end of its setup); once the school admin has switched it off, only settings.modules.manage
 *    switches it back on.
 * Checked on the request's own access (AccessContext::currentCan), so a job or the console is refused.
 *
 * Switching on refuses while a module in `switch.requires` is off (`settings.module.requires`), or with the
 * module's readiness refusal as it is. Switching off refuses while another switched-on module requires it
 * (`settings.module.required_by`), and keeps the row with enabled_at null. Switching to the state it is already in
 * changes nothing. An unknown module, or one with no switch, is refused (`settings.module.not_switchable`). The
 * school's switches are serialised (a transaction-scoped advisory lock), so two switches at once cannot leave a
 * module on whose requirement was switched off. Audited through SchoolModule.
 */
final readonly class SwitchModule
{
    public function __construct(private CurrentSchool $current, private ModuleList $list, private SchoolModules $modules) {}

    public function handle(string $moduleKey, bool $on): void
    {
        $school = $this->current->require();
        $manifest = $this->list->manifest($moduleKey);

        if ($manifest?->switch === null) {
            throw new FieldError('module', 'settings.module.not_switchable');
        }

        DB::transaction(function () use ($school, $manifest, $on): void {
            DB::select('select pg_advisory_xact_lock(hashtext(?))', ['school_modules:'.$school->id]);
            $this->modules->forget();

            $on ? $this->switchOn($manifest->key, $manifest->switch) : $this->switchOff($manifest->key);
        });
    }

    private function switchOn(string $key, ModuleSwitch $switch): void
    {
        $row = $this->modules->row($key);
        $mayAsSetup = $row === null && $switch->setupPermission !== null && AccessContext::currentCan($switch->setupPermission);

        if (! AccessContext::currentCan(PermissionRegistry::SETTINGS_MODULES) && ! $mayAsSetup) {
            throw new AuthorizationException;
        }

        if ($row?->enabled_at !== null) {
            return;
        }

        foreach ($switch->requires as $required) {
            if (! $this->modules->isOn($required)) {
                throw new FieldError('module', 'settings.module.requires');
            }
        }

        if ($switch->readiness !== null) {
            // The manifest refuses a readiness class that is not a ModuleReadiness (ModuleSwitch::fromArray).
            /** @var ModuleReadiness $check */
            $check = app()->make($switch->readiness);
            $refusal = $check->refusal();
            if ($refusal !== null) {
                throw $refusal;
            }
        }

        $row ??= new SchoolModule(['module_key' => $key]);
        $row->enabled_at = now();
        $row->save();
    }

    private function switchOff(string $key): void
    {
        if (! AccessContext::currentCan(PermissionRegistry::SETTINGS_MODULES)) {
            throw new AuthorizationException;
        }

        $row = $this->modules->row($key);
        if ($row?->enabled_at === null) {
            return;
        }

        foreach ($this->list->switchable() as $other) {
            if (in_array($key, $other->switch->requires ?? [], true) && $this->modules->isOn($other->key)) {
                throw new FieldError('module', 'settings.module.required_by');
            }
        }

        $row->enabled_at = null;
        $row->save();
    }
}
