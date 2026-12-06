<?php

declare(strict_types=1);

use App\Platform\Approvals\Livewire\Inbox;
use App\Platform\Authorization\PermissionRegistry;
use Illuminate\Support\Facades\Route;

// The approvals inbox (plan M5, E5), inside the /s/{school:slug} group (auth, school.web): every module's queue the user
// may decide, with its count and a link to the module's own page.

Route::livewire('/approvals', Inbox::class)->middleware('can:'.PermissionRegistry::APPROVALS_VIEW)->name('approvals.inbox');
