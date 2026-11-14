<?php

declare(strict_types=1);

namespace App\Platform\Settings\Actions;

use App\Platform\Http\FieldError;
use App\Platform\Settings\Models\SchoolSetting;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Saves one registered setting for the current school. The value must be of the setting's type exactly and pass
 * its rules, or it is refused as FieldError($key, 'settings.invalid'); an unregistered key throws
 * UnregisteredSetting. Written through the model, so the change is audited (with $reason), and a save of the
 * value already stored writes nothing. The permission is the screen's (each screen edits the keys its own
 * permission covers: settings.school.manage, settings.money.manage, a module's setup permission).
 */
final readonly class SaveSetting
{
    public function __construct(private CurrentSchool $current, private Settings $settings) {}

    public function handle(string $key, mixed $value, ?string $reason = null): void
    {
        $this->current->require();

        if (! $this->settings->definition($key)->accepts($value)) {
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
