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
use Closure;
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
        $this->locked($moduleKey, fn (string $key, ModuleSwitch $switch) => $on ? $this->switchOn($key, $switch) : $this->switchOff($key));
    }

    /**
     * The last step of a module's setup (Books setup, Fees' start page): switches it on only if it has never been
     * switched, as its setup permission may (R2), and says whether it did. A module already on, or switched off by
     * the school admin (only settings.modules.manage switches that back on), is left as it is, with no refusal:
     * the setup has done its part. Decided under the same lock as handle(), so a switch-off that lands between the
     * setup's commit and this call is seen. Otherwise refuses as handle() does (requires, readiness, permission).
     */
    public function switchOnAtSetup(string $moduleKey): bool
    {
        return $this->locked($moduleKey, function (string $key, ModuleSwitch $switch): bool {
            if ($this->modules->row($key) !== null) {
                return false;
            }

            $this->switchOn($key, $switch);

            return true;
        });
    }

    /**
     * Removes the module's school_modules row, as if it had never been switched, so its setup switches it on again
     * the first time (R2): for a platform owner's reset of the module's setup, run from the console
     * (ledger:reset-books), so it checks no permission. Refused while another module that requires it has a row,
     * switched on or off (`settings.module.required_by`); a module with no row is left as it is. Audited through
     * SchoolModule.
     */
    public function forgetAtReset(string $moduleKey): void
    {
        $this->locked($moduleKey, function (string $key): void {
            foreach ($this->list->switchable() as $other) {
                if (in_array($key, $other->switch->requires ?? [], true) && $this->modules->row($other->key) !== null) {
                    throw new FieldError('module', 'settings.module.required_by');
                }
            }

            $this->modules->row($key)?->delete();
        });
    }

    /**
     * Runs $then for a switchable module, in a transaction holding the school's switch lock (a transaction-scoped
     * advisory lock), with the remembered rows forgotten.
     *
     * @template TResult
     *
     * @param  Closure(string, ModuleSwitch): TResult  $then
     * @return TResult
     */
    private function locked(string $moduleKey, Closure $then): mixed
    {
        $school = $this->current->require();
        $switch = $this->list->manifest($moduleKey)->switch ?? throw new FieldError('module', 'settings.module.not_switchable');

        return DB::transaction(function () use ($school, $moduleKey, $switch, $then): mixed {
            DB::select('select pg_advisory_xact_lock(hashtext(?))', ['school_modules:'.$school->id]);
            $this->modules->forget();

            return $then($moduleKey, $switch);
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
