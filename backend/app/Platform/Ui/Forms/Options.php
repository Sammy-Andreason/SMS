<?php

declare(strict_types=1);

namespace App\Platform\Ui\Forms;

use BackedEnum;

/** Options for a kit select (`x-ui::field.select`): value => translated label. */
final class Options
{
    /**
     * Every case of $enum, labelled by the translation `{$prefix}{value}`.
     *
     * @param  class-string<BackedEnum>  $enum
     * @return array<string, string>
     */
    public static function fromEnum(string $enum, string $prefix): array
    {
        $options = [];
        foreach ($enum::cases() as $case) {
            $options[(string) $case->value] = __($prefix.$case->value);
        }

        return $options;
    }
}
