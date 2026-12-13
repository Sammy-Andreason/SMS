<?php

use App\Platform\Identity\Http\AuthController;
use App\Platform\Identity\Http\DevicesController;
use App\Platform\Identity\Http\MeController;
use App\Platform\Modules\ModuleList;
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
    });

    // Each module's v1 routes (app/Modules/<Module>/Routes/api_v1.php), in module order, each tagged with its module
    // so the route walker can require `module:<key>` on a switchable module's routes.
    foreach (app(ModuleList::class)->routeFiles('api_v1.php') as $module => $file) {
        Route::metadata(['module' => $module])->group($file);
    }
});
