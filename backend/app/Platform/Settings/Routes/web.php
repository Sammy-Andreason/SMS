<?php

declare(strict_types=1);

use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Settings\Livewire\Modules;
use App\Platform\Settings\Livewire\MoneySettings;
use App\Platform\Settings\Livewire\RoleForm;
use App\Platform\Settings\Livewire\Roles;
use App\Platform\Settings\Livewire\SchoolProfile;
use Illuminate\Support\Facades\Route;

// The school's settings, inside the /s/{school:slug} group (auth, school.web). The pages are listed, with their
// permissions, in SettingsPages.

Route::prefix('settings')->name('platform.settings.')->group(function (): void {
    Route::livewire('/school', SchoolProfile::class)->middleware('can:'.PermissionRegistry::SETTINGS_SCHOOL)->name('school');
    Route::livewire('/modules', Modules::class)->middleware('can:'.PermissionRegistry::SETTINGS_MODULES)->name('modules');
    // The money settings of the modules that are on (the principal's and the school admin's).
    Route::livewire('/money', MoneySettings::class)->middleware('can:'.PermissionRegistry::SETTINGS_MONEY)->name('money');
    // The school's staff roles (the school admin's alone). {role} is a role of this school: another school's is not found.
    Route::middleware('can:'.PermissionRegistry::ROLES_MANAGE)->group(function (): void {
        Route::livewire('/roles', Roles::class)->name('roles');
        Route::livewire('/roles/create', RoleForm::class)->name('roles.create');
        Route::livewire('/roles/{role}/edit', RoleForm::class)->name('roles.edit');
    });
});
