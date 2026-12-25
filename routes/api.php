<?php

use App\Http\Controllers\ApiController as C;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->middleware(['auth:sanctum', 'api.tenant', 'throttle:api'])->group(function () {
    Route::get('properties', [C::class, 'properties']);
    Route::get('availability', [C::class, 'availability']);
    Route::get('reservations', [C::class, 'index']);
    Route::post('reservations', [C::class, 'store']);
    Route::get('reservations/{reservation}', [C::class, 'show']);
    Route::post('reservations/{reservation}/cancel', [C::class, 'cancel']);
});
