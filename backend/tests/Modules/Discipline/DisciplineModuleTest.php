<?php

declare(strict_types=1);

use App\Modules\Discipline\DisciplinePermission;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\Role;
use App\Platform\Modules\ModuleList;

it('declares the four discipline permissions under their constants', function (): void {
    $manifest = app(ModuleList::class)->manifest('discipline');

    expect(array_keys($manifest->permissions ?? []))->toBe([
        DisciplinePermission::NOTE_CREATE,
        DisciplinePermission::NOTE_VIEW_ALL,
        DisciplinePermission::NOTE_VIEW_CHILD,
        DisciplinePermission::NOTE_VIEW_SELF,
    ])
        ->and(app(PermissionRegistry::class)->allows(Role::Principal, DisciplinePermission::NOTE_VIEW_ALL))->toBeTrue()
        ->and(app(PermissionRegistry::class)->allows(Role::Facilitator, DisciplinePermission::NOTE_VIEW_ALL))->toBeFalse();
});

it('declares no settings and no nav yet', function (): void {
    $manifest = app(ModuleList::class)->manifest('discipline');

    expect($manifest?->settings)->toBe([])
        ->and($manifest?->nav)->toBe([]);
});
