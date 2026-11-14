<?php

declare(strict_types=1);

namespace App\Platform\Settings;

use App\Platform\Authorization\PermissionRegistry;

/**
 * The settings the Platform itself registers: the school's short name and postal address, which the receipt (D29)
 * and the reminder text use; `schools` has neither. Edited by the school admin on the School profile screen.
 */
final class PlatformSettings
{
    public const string SHORT_NAME = 'school.short_name';

    public const string ADDRESS_LINES = 'school.address_lines';

    /** At most this many address lines. */
    public const int ADDRESS_LINES_MAX = 4;

    /**
     * @return list<SettingDefinition>
     */
    public static function definitions(): array
    {
        return [
            SettingDefinition::make(self::SHORT_NAME, SettingType::String, ComputedDefault::SchoolShortName, ['required', 'max:20'], PermissionRegistry::SETTINGS_SCHOOL),
            SettingDefinition::make(self::ADDRESS_LINES, SettingType::List, [], ['max:'.self::ADDRESS_LINES_MAX], PermissionRegistry::SETTINGS_SCHOOL),
        ];
    }

    /**
     * An address typed one line per line, as stored: each line trimmed, blank lines dropped.
     *
     * @return list<string>
     */
    public static function addressLines(string $text): array
    {
        return array_values(array_filter(array_map(trim(...), preg_split('/\R/', $text) ?: []), fn (string $line): bool => $line !== ''));
    }
}
