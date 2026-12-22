<?php

declare(strict_types=1);

namespace App\Platform\Settings\Actions;

use App\Platform\Authorization\AccessContext;
use App\Platform\Http\FieldError;
use App\Platform\Modules\ModuleList;
use App\Platform\Settings\Contracts\SettingGuard;
use App\Platform\Settings\Models\SchoolSetting;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Saves registered settings for the current school. A setting that declares a `permission` (or a list: any one) needs it on the
 * request's own access (AccessContext::currentCan, so a job or the console is refused), or AuthorizationException.
 * Each value must be of its setting's type exactly and pass its rules, or it is refused as
 * FieldError($key, 'settings.invalid'), and nothing is saved; an unregistered key throws UnregisteredSetting.
 * Written through the model, so each change is audited (with $reason); a value already stored writes nothing, nor does
 * null for a setting with no stored row (a nullable setting not set stays not set, and nobody becomes its last changer).
 * A write-once setting that holds a value refuses any other (FieldError($key, 'settings.write_once')). Then each module
 * whose settings the save changes has its guards (manifest `settingGuards`, Contracts\SettingGuard) called with its
 * changed values, under the lock and before anything is written: a refusal saves nothing.
 * The school's setting writes are serialised (Settings::lockWrites(), a transaction-scoped advisory lock), so two
 * first saves of a key cannot both insert, and an Action holding it reads a limit no save changes under it.
 *
 * $key is always the caller's own constant, never one taken from user input: a setting without a permission is
 * guarded only by the screen that edits it.
 */
final readonly class SaveSetting
{
    public function __construct(private CurrentSchool $current, private Settings $settings, private ModuleList $modules) {}

    public function handle(string $key, mixed $value, ?string $reason = null): void
    {
        $this->many([$key => $value], $reason);
    }

    /**
     * Saves several settings together: all of them, or none.
     *
     * @param  array<string, mixed>  $values  setting key => value
     */
    public function many(array $values, ?string $reason = null): void
    {
        $this->current->require();

        $this->authorize(array_keys($values));

        foreach ($values as $key => $value) {
            $definition = $this->settings->definition($key);

            if (! $definition->accepts($value)) {
                throw new FieldError($key, 'settings.invalid');
            }
        }

        DB::transaction(function () use ($values, $reason): void {
            $this->settings->lockWrites();

            // Read under the lock, so a write-once value another save stored first is seen.
            $stored = SchoolSetting::query()->whereIn('key', array_keys($values))->pluck('value', 'key')->all();
            $changed = array_filter($values, fn (mixed $value, string $key): bool => array_key_exists($key, $stored) ? $stored[$key] !== $value : $value !== null, ARRAY_FILTER_USE_BOTH);

            foreach (array_keys($changed) as $key) {
                if ($this->settings->definition($key)->writeOnce && ($stored[$key] ?? null) !== null) {
                    throw new FieldError($key, 'settings.write_once');
                }
            }

            $this->guard($changed);

            foreach ($changed as $key => $value) {
                $setting = SchoolSetting::query()->where('key', $key)->first() ?? new SchoolSetting(['key' => $key]);
                $setting->value = $value;
                $setting->withAuditReason($reason)->save();
            }
        });
    }

    /**
     * Calls the guards of each module that owns a key of $changed with that module's changed values (the guards read
     * what they were not handed as stored, under the lock the caller holds). A setting of no module (a Platform one)
     * has no guard.
     *
     * @param  array<string, mixed>  $changed
     */
    private function guard(array $changed): void
    {
        foreach ($this->modules->all as $manifest) {
            $values = array_intersect_key($changed, $manifest->settings);
            if ($values === []) {
                continue;
            }
            foreach ($manifest->settingGuards as $class) {
                $guard = app($class);
                if (! $guard instanceof SettingGuard) {
                    throw new LogicException("[{$class}] is no setting guard.");
                }
                $guard->check($values, $this->settings);
            }
        }
    }

    /**
     * Throws AuthorizationException unless the request's own access may save every one of $keys (each setting's
     * permission, or any one of its list). many() asks it first; an Action that checks its input before saving asks it
     * before that, so a refused caller learns nothing of the input (C13 simplify #4).
     *
     * @param  list<string>  $keys
     */
    public function authorize(array $keys): void
    {
        foreach ($keys as $key) {
            if (! $this->settings->definition($key)->permits(AccessContext::currentCan(...))) {
                throw new AuthorizationException;
            }
        }
    }

    /**
     * Removes the stored value of $key, so it reads its default again; write-once or not, and with no permission
     * checked: for a platform owner's reset run from the console (ledger:reset-books), never from a screen. Audited
     * as the row's delete, with $reason. Nothing stored writes nothing.
     */
    public function clearForReset(string $key, ?string $reason = null): void
    {
        $this->current->require();
        $this->settings->definition($key);

        DB::transaction(function () use ($key, $reason): void {
            $this->settings->lockWrites();
            SchoolSetting::query()->where('key', $key)->first()?->withAuditReason($reason)->delete();
        });
    }
}
