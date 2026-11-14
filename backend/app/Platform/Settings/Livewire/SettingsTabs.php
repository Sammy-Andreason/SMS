<?php

declare(strict_types=1);

namespace App\Platform\Settings\Livewire;

use App\Platform\Authorization\AccessContext;
use App\Platform\Settings\SettingsPages;
use App\Platform\Tenancy\CurrentSchool;

/** For a settings screen: the tabs (SettingsPages) the user may open, as `<x-ui::tabs>` takes them. */
trait SettingsTabs
{
    /**
     * @return array{tabs: list<string>, labels: array<string, string>, urls: array<string, string>}
     */
    protected function settingsTabs(): array
    {
        $school = app(CurrentSchool::class)->require();
        $tabs = ['tabs' => [], 'labels' => [], 'urls' => []];

        foreach (SettingsPages::for(AccessContext::current()) as $key => $page) {
            $tabs['tabs'][] = $key;
            $tabs['labels'][$key] = (string) __($page['label']);
            $tabs['urls'][$key] = route($page['route'], ['school' => $school]);
        }

        return $tabs;
    }
}
