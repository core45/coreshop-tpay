<?php

declare(strict_types=1);

use Core45\Tpay\Http\Controllers\TpayReturnController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Tpay routes
|--------------------------------------------------------------------------
|
| Middleware is the trap here, not the path. loadRoutesFrom() registers routes with
| NO middleware group at all.
|
| Registered unconditionally, never behind config('tpay.active'): with route:cache,
| flipping the flag on in production would not add the routes, and payments would
| initiate but never confirm. The METHOD is gated instead, via the registry's
| `active` flag.
|
*/

// Everything the customer's browser touches needs `web` explicitly, otherwise there is
// no session and no cookie.
Route::middleware('web')->group(function (): void {
    Route::get('payment/tpay/success', [TpayReturnController::class, 'success'])->name('tpay.return.success');
    Route::get('payment/tpay/error', [TpayReturnController::class, 'error'])->name('tpay.return.error');
});
