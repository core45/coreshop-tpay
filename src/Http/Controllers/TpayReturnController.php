<?php

declare(strict_types=1);

namespace Core45\Tpay\Http\Controllers;

use Core45\Payments\Support\OrderReturnReference;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * Where the customer's browser lands after Tpay is done with them.
 *
 * These routes decide nothing. The signed notification is the only thing that marks an
 * order paid; the return URL can be opened by anyone. All this does is show the right
 * page, forwarding the order reference when it resolves so a customer whose session was
 * lost still lands on the checkout success or failed page.
 */
final class TpayReturnController extends Controller
{
    public function success(Request $request): RedirectResponse
    {
        return $this->redirectTo($request, 'payments-core.routes.checkout_success', 'front.checkout.payment.success');
    }

    public function error(Request $request): RedirectResponse
    {
        return $this->redirectTo($request, 'payments-core.routes.checkout_failed', 'front.checkout.payment.failed');
    }

    private function redirectTo(Request $request, string $configKey, string $defaultRouteName): RedirectResponse
    {
        $routeName = (string) config($configKey, $defaultRouteName);

        $order = OrderReturnReference::resolve($request);

        if ($order !== null) {
            return redirect()->to(OrderReturnReference::localizedRoute($routeName, $order));
        }

        return redirect()->route($routeName);
    }
}
