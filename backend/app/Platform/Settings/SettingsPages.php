<?php

declare(strict_types=1);

namespace App\Platform\Settings;

use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\PermissionRegistry;

/**
 * The settings screens, in tab order: each one's route, tab label and permission. The screens' tabs and the
 * navigation's Settings entry both read it: the entry shows to whoever may open any of them, and links to the
 * first they may.
 */
final class SettingsPages
{
    /** @var array<string, array{route: string, label: string, permission: string}> tab key => page */
    public const array PAGES = [
        'school' => ['route' => 'platform.settings.school', 'label' => 'settings.tabs.school', 'permission' => PermissionRegistry::SETTINGS_SCHOOL],
        'modules' => ['route' => 'platform.settings.modules', 'label' => 'settings.tabs.modules', 'permission' => PermissionRegistry::SETTINGS_MODULES],
        'money' => ['route' => 'platform.settings.money', 'label' => 'settings.tabs.money', 'permission' => PermissionRegistry::SETTINGS_MONEY],
        'roles' => ['route' => 'platform.settings.roles', 'label' => 'settings.tabs.roles', 'permission' => PermissionRegistry::ROLES_MANAGE],
    ];

    /**
     * The pages $access may open, in tab order.
     *
     * @return array<string, array{route: string, label: string, permission: string}>
     */
    public static function for(?AccessContext $access): array
    {
        return array_filter(self::PAGES, fn (array $page): bool => $access?->can($page['permission']) === true);
    }
}
