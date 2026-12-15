<?php

use App\Platform\Files\Http\AppDownloadFile;
use App\Platform\Identity\Http\AuthController;
use App\Platform\Identity\Http\DevicesController;
use App\Platform\Identity\Http\MeController;
use App\Platform\Identity\Http\PushTokenController;
use App\Platform\Modules\ModuleList;
use App\Platform\Notifications\Http\InboxController;
use Illuminate\Support\Facades\Route;

// Loaded under the `api` prefix and middleware group (which carries RequireAppVersion; see bootstrap/app.php).
Route::prefix('v1')->group(function (): void {
    Route::prefix('auth')->group(function (): void {
        Route::post('request-code', [AuthController::class, 'requestCode']);
        Route::post('verify-code', [AuthController::class, 'verifyCode']);
        Route::post('logout', [AuthController::class, 'logout'])->middleware('auth:sanctum');
    });

    // The signed-in user, across schools (no {school}: ARCHITECTURE 7).
    Route::prefix('me')->middleware('auth:sanctum')->group(function (): void {
        Route::get('/', [MeController::class, 'show']);
        Route::get('devices', [DevicesController::class, 'index']);
        Route::delete('devices/{deviceId}', [DevicesController::class, 'destroy']);
        Route::put('devices/current/push-token', [PushTokenController::class, 'update']);
    });

    // The app inbox (Platform: no module owns it). Marking read is idempotent by nature, so no Idempotency-Key (S18).
    Route::middleware(['auth:sanctum', 'school'])->prefix('schools/{school}/inbox')->group(function (): void {
        Route::get('/', [InboxController::class, 'index'])->can('platform.inbox.view');
        Route::get('unread-count', [InboxController::class, 'unreadCount'])->can('platform.inbox.view');
        Route::post('read-all', [InboxController::class, 'readAll'])->can('platform.inbox.view');
        Route::post('{notification}/read', [InboxController::class, 'read'])->can('platform.inbox.view');
    });

    // A stored file the app opens from a short-lived link FileStore::appUrl() signed (plan F2, P10): no token, no
    // session, no `can:`. The signature is the authority, minted only by an endpoint that checked its own permission;
    // `signed` runs first, so an unsigned or altered link never reaches the school (SetSignedSchool). The parameter is
    // `tenant`, not `school`: this is not a school route of a signed-in user.
    Route::get('files/{tenant}/{file}', AppDownloadFile::class)
        ->middleware(['signed', 'school.signed'])
        ->name('platform.files.app');

    // Each module's v1 routes (app/Modules/<Module>/Routes/api_v1.php), in module order, each tagged with its module
    // so the route walker can require `module:<key>` on a switchable module's routes.
    foreach (app(ModuleList::class)->routeFiles('api_v1.php') as $module => $file) {
        Route::metadata(['module' => $module])->group($file);
    }
});
