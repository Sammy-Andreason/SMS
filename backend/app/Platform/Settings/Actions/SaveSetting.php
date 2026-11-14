<?php

declare(strict_types=1);

namespace App\Platform\Settings\Actions;

use App\Platform\Authorization\AccessContext;
use App\Platform\Http\FieldError;
use App\Platform\Settings\Models\SchoolSetting;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Saves one registered setting for the current school. A setting that declares a `permission` needs it on the
 * request's own access (AccessContext::currentCan, so a job or the console is refused), or AuthorizationException.
 * The value must be of the setting's type exactly and pass its rules, or it is refused as
 * FieldError($key, 'settings.invalid'); an unregistered key throws UnregisteredSetting. Written through the model,
 * so the change is audited (with $reason), and a save of the value already stored writes nothing.
 *
 * $key is always the caller's own constant, never one taken from user input: a setting without a permission is
 * guarded only by the screen that edits it.
 */
final readonly class SaveSetting
{
    public function __construct(private CurrentSchool $current, private Settings $settings) {}

    public function handle(string $key, mixed $value, ?string $reason = null): void
    {
        $this->current->require();
        $definition = $this->settings->definition($key);

        if ($definition->permission !== null && ! AccessContext::currentCan($definition->permission)) {
            throw new AuthorizationException;
        }

        if (! $definition->accepts($value)) {
            throw new FieldError($key, 'settings.invalid');
        }

        try {
            $this->write($key, $value, $reason);
        } catch (UniqueConstraintViolationException) {
            // Another request saved the key's first value between this one's read and its insert: update that row.
            $this->write($key, $value, $reason);
        }
    }

    private function write(string $key, mixed $value, ?string $reason): void
    {
        DB::transaction(function () use ($key, $value, $reason): void {
            $setting = SchoolSetting::query()->where('key', $key)->lockForUpdate()->first() ?? new SchoolSetting(['key' => $key]);
            $setting->value = $value;
            $setting->withAuditReason($reason)->save();
        });
    }
}
