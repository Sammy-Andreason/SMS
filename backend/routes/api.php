<?php

use App\Platform\Identity\Http\AuthController;
use Illuminate\Support\Facades\Route;

// Loaded under the `api` prefix and middleware group (which carries RequireAppVersion; see bootstrap/app.php).
Route::prefix('v1')->group(function (): void {
    Route::prefix('auth')->group(function (): void {
        Route::post('request-code', [AuthController::class, 'requestCode']);
        Route::post('verify-code', [AuthController::class, 'verifyCode']);
        Route::post('logout', [AuthController::class, 'logout'])->middleware('auth:sanctum');
    });

    // Each module's v1 routes (app/Modules/<Module>/Routes/api_v1.php), in module order.
    $files = glob(app_path('Modules/*/Routes/api_v1.php'));
    $files = $files === false ? [] : $files;
    sort($files);

    foreach ($files as $file) {
        Route::group([], $file);
    }
});
