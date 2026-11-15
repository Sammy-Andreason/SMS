<?php

declare(strict_types=1);

use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Files\Http\DownloadFile;
use Illuminate\Support\Facades\Route;

// Stored files, inside the /s/{school:slug} group (auth, school.web). Only a link FileStore::temporaryUrl() signed
// opens one: `can:` lets any staff member or support through, and `signed` that it came from a screen that checked
// its own permission first.

Route::get('/files/{file}', DownloadFile::class)
    ->middleware(['can:'.PermissionRegistry::FILES_DOWNLOAD, 'signed'])
    ->name('platform.files.download');
