<?php

declare(strict_types=1);

use App\Modules\Fees\FeesPermission as P;
use App\Modules\Fees\Http\Api\V1\ChildFeesController;
use App\Modules\Fees\Http\Api\V1\ClaimsController;
use Illuminate\Support\Facades\Route;

// Fees' v1 API, under /api/v1 (routes/api.php): the parent app's fees and payment proof (Stage 2 part 3). Fees is
// switchable, so its routes carry `module:fees` after `school` and after their `can:`.
Route::middleware(['auth:sanctum', 'school'])->prefix('schools/{school}')->group(function (): void {
    // A parent's child: anyone else's is a 404 (ChildGuard). `can:` runs before `module:`, so a caller without the
    // permission is refused the same whether fees are on or off.
    Route::middleware(['can:'.P::CHILD_VIEW, 'module:fees'])->group(function (): void {
        Route::get('children/{student}/fees', [ChildFeesController::class, 'show']);
        Route::get('children/{student}/fees/payments', [ChildFeesController::class, 'payments']);
        Route::get('children/{student}/fees/payments/{payment}/receipt', [ChildFeesController::class, 'receipt']);
        Route::get('children/{student}/fees/claims', [ClaimsController::class, 'index']);
    });

    // Payment proof from the app: a create with the phone's id (CreatesWithClientId), so no Idempotency-Key.
    Route::middleware(['can:'.P::CLAIM_CREATE, 'module:fees'])->group(function (): void {
        Route::post('children/{student}/fees/claims', [ClaimsController::class, 'store']);
    });
});
