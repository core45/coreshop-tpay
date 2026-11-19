<?php

declare(strict_types=1);

use Core45\Tpay\Http\Controllers\TpayReturnController;
use Core45\Tpay\Http\Controllers\TpayWebhookController;
use Core45\Tpay\TpayServiceProvider;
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

// The notification is server-to-server and signature-authenticated. Bare-loaded, so it
// never reaches ValidateCsrfToken: no `api/` prefix and no exemption needed. Do not add
// the `web` group here: it would demand a CSRF token Tpay has no way to send.
Route::post(TpayServiceProvider::WEBHOOK_PATH, TpayWebhookController::class)->name('tpay.webhook');

// Everything the customer's browser touches needs `web` explicitly, otherwise there is
// no session and no cookie.
Route::middleware('web')->group(function (): void {
    Route::get('payment/tpay/success', [TpayReturnController::class, 'success'])->name('tpay.return.success');
    Route::get('payment/tpay/error', [TpayReturnController::class, 'error'])->name('tpay.return.error');
});
