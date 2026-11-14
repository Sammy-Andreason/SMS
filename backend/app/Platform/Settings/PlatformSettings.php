<?php

declare(strict_types=1);

namespace App\Platform\Settings;

/**
 * The settings the Platform itself registers, in the manifest `settings` format: the school's short name and
 * postal address, which the receipt (D29) and the reminder text use; `schools` has neither. Edited by the school
 * admin on the School profile screen (settings.school.manage).
 */
final class PlatformSettings
{
    public const string SHORT_NAME = 'school.short_name';

    public const string ADDRESS_LINES = 'school.address_lines';

    /** At most this many address lines. */
    public const int ADDRESS_LINES_MAX = 4;

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function definitions(): array
    {
        return [
            self::SHORT_NAME => [
                'type' => SettingType::String->value,
                'default' => SettingDefinition::computed(SettingDefinition::SCHOOL_NAME_SHORT),
                'rules' => ['required', 'max:20'],
            ],
            self::ADDRESS_LINES => [
                'type' => SettingType::List->value,
                'default' => [],
                'rules' => ['max:'.self::ADDRESS_LINES_MAX],
            ],
        ];
    }
}
