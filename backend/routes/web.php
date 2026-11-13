<?php

use App\Platform\Identity\Http\WebLogoutController;
use App\Platform\Identity\Livewire\NotLinked;
use App\Platform\Identity\Livewire\OtpLogin;
use App\Platform\Identity\Livewire\SchoolChooser;
use App\Platform\Ui\Livewire\SchoolHome;
use Illuminate\Support\Facades\Route;

// The staff web (ARCHITECTURE 1.6). Loaded under the `web` middleware group.

Route::redirect('/', '/schools');

Route::middleware('guest')->group(function (): void {
    Route::livewire('/login', OtpLogin::class)->name('login');
    // A school's own sign-in page. The parameter is not `{school}`: this page is public, and every route with a
    // `school` parameter is a tenant route that the guard rails require to run school.web and a permission.
    Route::livewire('/s/{schoolSlug}/login', OtpLogin::class)->name('school.login');
});

Route::middleware('auth')->group(function (): void {
    Route::post('/logout', WebLogoutController::class)->name('logout');
    Route::livewire('/schools', SchoolChooser::class)->name('schools');
    Route::livewire('/not-linked', NotLinked::class)->name('not-linked');
});

// One school's screens. school.web (SetSchoolTenant) sets the school and the user's access on every request,
// Livewire updates included; every route here declares its permission with `can:`.
Route::middleware(['auth', 'school.web'])->prefix('s/{school:slug}')->group(function (): void {
    Route::livewire('/', SchoolHome::class)->middleware('can:school.structure.view')->name('school.home');

    // Each module's web screens (app/Modules/<Module>/Routes/web.php), in module order.
    $files = glob(app_path('Modules/*/Routes/web.php'));
    $files = $files === false ? [] : $files;
    sort($files);

    foreach ($files as $file) {
        Route::group([], $file);
    }
});
