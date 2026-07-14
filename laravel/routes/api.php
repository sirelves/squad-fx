<?php

declare(strict_types=1);

use App\Http\Controllers\FxController;
use Illuminate\Support\Facades\Route;

Route::prefix('operations')->group(function (): void {
    Route::post('/', [FxController::class, 'store']);
    Route::get('/{id}', [FxController::class, 'show']);
    Route::post('/{id}/webhooks', [FxController::class, 'webhook']);
    Route::post('/{id}/advance', [FxController::class, 'advance']);
    Route::post('/{id}/inject-lost-event', [FxController::class, 'injectLostEvent']);
});

Route::post('reconcile', [FxController::class, 'reconcile']);
