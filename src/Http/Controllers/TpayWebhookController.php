<?php

declare(strict_types=1);

namespace Core45\Tpay\Http\Controllers;

use App\Models\Order;
use Core45\Payments\Actions\MarkOrderAsPaid;
use Core45\Tpay\DTO\TpayNotification;
use Core45\Tpay\Services\TpaySignatureVerifier;
use Core45\Tpay\Support\LatePaymentCondition;
use Core45\Tpay\TpayPaymentMethod;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * The single Tpay notification endpoint, and the only automatic path that marks a Tpay
 * order paid (decision D5).
 *
 * The checks run in a fixed order and the first one that matches ends the request:
 *
 * 1. JWS invalid or missing                    400 FALSE
 * 2. not a payment notification (no tr_id)     200 {"result":true}
 * 3. md5sum or merchant id invalid             400 FALSE
 * 4. no order for tr_crc                       200 TRUE
 * 5. order soft-deleted                        200 TRUE
 * 6. test notification the shop does not take  200 TRUE
 * 7. status not TRUE / PAID                    200 TRUE (a CHARGEBACK on a paid order warns)
 * 8. title is not a recorded payment attempt   400 FALSE
 * 9. currency mismatch                         200 TRUE
 * 10. amount mismatch or underpayment          200 TRUE
 * 11. otherwise: MarkOrderAsPaid               200 TRUE
 *
 * 400 makes Tpay retry for about two days and e-mail the merchant, which is wanted only
 * where a human can fix the cause (a wrong security code, an attempt worth a look).
 * Everything a retry cannot change is acknowledged. Never log the raw body, `md5sum`,
 * `tr_email` or the JWS header.
 */
final class TpayWebhookController extends Controller
{
    private const string GATEWAY = 'tpay';

    private const string CHARGEBACK = 'CHARGEBACK';

    public function __invoke(
        Request $request,
        TpaySignatureVerifier $verifier,
        MarkOrderAsPaid $markOrderAsPaid,
        TpayPaymentMethod $paymentMethod,
    ): Response {
        if (!$verifier->hasValidSignature($request)) {
            return $this->invalidSignature($request);
        }

        // Every decision below reads the signed bytes, never request input.
        $notification = TpayNotification::fromRawBody($request->getContent());

        if (!$notification->isPayment()) {
            return $this->notAPayment($request);
        }

        if (!$verifier->hasValidChecksum($notification->fields)) {
            return $this->invalidChecksum($request, $notification);
        }

        $order = $this->findOrder($notification->orderReference());

        if (!$order instanceof Order) {
            return $this->unknownOrder($notification);
        }

        if ($order->trashed()) {
            return $this->deletedOrder($order, $notification);
        }

        if ($notification->isTest() && !$this->acceptsTestNotifications()) {
            return $this->ignoredTestNotification($order, $notification);
        }

        if (!$notification->isPaid()) {
            return $this->ignoredStatus($order, $notification);
        }

        $attempts = $paymentMethod->attemptsFor($order);
        $title = (string) $notification->title();

        if (!array_key_exists($title, $attempts)) {
            return $this->unknownAttempt($order, $title);
        }

        if (!$this->currencyMatches($notification, $paymentMethod->orderCurrency($order))) {
            return $this->currencyMismatch($order, $notification, $paymentMethod->orderCurrency($order));
        }

        $expectedAmount = $paymentMethod->chargeableAmount($order);

        if (!$this->amountMatches($notification, $expectedAmount)) {
            return $this->amountMismatch($order, $notification, $expectedAmount);
        }

        return $this->confirm($markOrderAsPaid, $order, $notification, $title, $attempts[$title]);
    }

    private function invalidSignature(Request $request): Response
    {
        Log::warning('Tpay webhook: signature verification failed', ['ip' => $request->ip()]);

        return $this->refuse();
    }

    private function notAPayment(Request $request): Response
    {
        Log::info('Tpay webhook: signed notification is not a payment, acknowledged', [
            'content_type' => $request->headers->get('Content-Type'),
            'body_length' => strlen($request->getContent()),
        ]);

        return response()->json(['result' => true]);
    }

    private function invalidChecksum(Request $request, TpayNotification $notification): Response
    {
        Log::warning('Tpay webhook: md5sum or merchant id check failed', [
            'ip' => $request->ip(),
            'title' => $notification->title(),
        ]);

        return $this->refuse();
    }

    private function unknownOrder(TpayNotification $notification): Response
    {
        Log::warning('Tpay webhook: no matching order', [
            'order_reference' => $notification->orderReference(),
            'title' => $notification->title(),
        ]);

        return $this->acknowledge();
    }

    private function deletedOrder(Order $order, TpayNotification $notification): Response
    {
        Log::error('Tpay webhook: notification for a deleted order, left untouched', [
            'order' => $order->uuid,
            'title' => $notification->title(),
            'status' => $notification->status(),
        ]);

        return $this->acknowledge();
    }

    private function ignoredTestNotification(Order $order, TpayNotification $notification): Response
    {
        // A production account left in test mode lets the payer choose "paid" without paying.
        Log::warning('Tpay webhook: test notification ignored in production', [
            'order' => $order->uuid,
            'title' => $notification->title(),
        ]);

        return $this->acknowledge();
    }

    private function ignoredStatus(Order $order, TpayNotification $notification): Response
    {
        $context = [
            'order' => $order->uuid,
            'title' => $notification->title(),
            'status' => $notification->status(),
        ];

        // The shop records no chargebacks. On a paid order the merchant has to check the
        // refund or chargeback in the Tpay panel and settle the order by hand.
        if ($order->paid && $notification->status() === self::CHARGEBACK) {
            Log::warning('Tpay webhook: chargeback for a paid order, check the refund or chargeback in the Tpay panel', $context);
        } else {
            Log::info('Tpay webhook: status ignored', $context);
        }

        return $this->acknowledge();
    }

    private function unknownAttempt(Order $order, string $title): Response
    {
        // Decision D7: only a transaction this shop created can confirm an order.
        Log::error('Tpay webhook: title is not a recorded payment attempt for the order', [
            'order' => $order->uuid,
            'title' => $title,
        ]);

        return $this->refuse();
    }

    private function currencyMismatch(Order $order, TpayNotification $notification, string $expectedCurrency): Response
    {
        Log::error('Tpay webhook: currency does not match the order, not marked paid', [
            'order' => $order->uuid,
            'title' => $notification->title(),
            'expected_currency' => $expectedCurrency,
            'received_currency' => $notification->currency(),
        ]);

        return $this->acknowledge();
    }

    private function amountMismatch(Order $order, TpayNotification $notification, int $expectedAmount): Response
    {
        Log::error('Tpay webhook: amount does not match the order total, not marked paid', [
            'order' => $order->uuid,
            'title' => $notification->title(),
            'expected_amount' => $expectedAmount,
            'tr_amount' => $notification->fields['tr_amount'] ?? null,
            'tr_paid' => $notification->fields['tr_paid'] ?? null,
        ]);

        return $this->acknowledge();
    }

    private function confirm(
        MarkOrderAsPaid $markOrderAsPaid,
        Order $order,
        TpayNotification $notification,
        string $title,
        string $transactionId,
    ): Response {
        // Read before handle(), which marks the model paid; reported only once it records.
        $latePaymentCondition = LatePaymentCondition::for($order);

        // `tpay_payment` is a top-level data key on purpose: MarkOrderAsPaid merges `data`
        // one level deep, so writing under `tpay` would replace the attempts map with the
        // copy read here, before the row lock.
        $gatewayData = [
            'payment_gateway_order_id' => $transactionId,
            'payment_gateway_statement' => $title,
            'data' => [
                'tpay_payment' => [
                    'title' => $title,
                    'transaction_id' => $transactionId,
                    'paid_amount' => (int) $notification->paidAmount(),
                    'test_mode' => $notification->isTest(),
                ],
            ],
        ];

        if ($notification->channel() !== null) {
            $gatewayData['payment_gateway_method_id'] = $notification->channel();
        }

        if (!$markOrderAsPaid->handle($order, self::GATEWAY, $gatewayData)) {
            $this->logAlreadyPaid($order, $title);

            return $this->acknowledge();
        }

        Log::info('Tpay webhook: payment accepted', [
            'order' => $order->uuid,
            'title' => $title,
            'status' => $notification->status(),
            'tr_amount' => $notification->fields['tr_amount'] ?? null,
            'tr_paid' => $notification->fields['tr_paid'] ?? null,
            'test_mode' => $notification->fields['test_mode'] ?? null,
            'has_currency' => $notification->currency() !== null,
            'channel' => $notification->channel(),
        ]);

        if ($latePaymentCondition !== null) {
            // Decision D8: the money has been taken, so the payment stays recorded, but
            // someone has to look at the order and its stock.
            Log::error('Tpay webhook: late payment recorded as paid, check the order and its stock', [
                'order' => $order->uuid,
                'title' => $title,
                'condition' => $latePaymentCondition,
            ]);
        }

        return $this->acknowledge();
    }

    /**
     * handle() returned false: the order was already paid. The same title is a replayed
     * delivery; a different one is a second payment the merchant has to refund.
     */
    private function logAlreadyPaid(Order $order, string $title): void
    {
        // handle() does not sync the model when it returns early. A concurrent delivery
        // may have paid the order after this request read it, so re-read the row.
        $order->refresh();

        $payment = ((array) $order->data)['tpay_payment'] ?? null;
        $paidTitle = is_array($payment) && is_string($payment['title'] ?? null) ? $payment['title'] : null;

        if ($paidTitle === $title) {
            Log::info('Tpay webhook: duplicate delivery for an already-paid order', [
                'order' => $order->uuid,
                'title' => $title,
            ]);

            return;
        }

        Log::critical('Tpay webhook: second payment for an already-paid order, refund it in the Tpay panel', [
            'order' => $order->uuid,
            'paid_title' => $paidTitle,
            'new_title' => $title,
        ]);
    }

    private function findOrder(?string $reference): ?Order
    {
        if ($reference === null) {
            return null;
        }

        /** @var class-string<Order> $model */
        $model = config('payments-core.order_model', Order::class);

        return $model::query()->withTrashed()->where('uuid', $reference)->first();
    }

    private function acceptsTestNotifications(): bool
    {
        return (bool) config('tpay.sandbox', true) || (bool) config('tpay.accept_test_notifications', false);
    }

    /**
     * Tpay settles PLN, so a notification without `tr_currency` can only be a PLN payment.
     */
    private function currencyMatches(TpayNotification $notification, string $orderCurrency): bool
    {
        $currency = $notification->currency();

        return $currency === null ? $orderCurrency === 'PLN' : $currency === $orderCurrency;
    }

    private function amountMatches(TpayNotification $notification, int $expectedAmount): bool
    {
        $amount = $notification->amount();
        $paidAmount = $notification->paidAmount();

        return $amount === $expectedAmount && $paidAmount !== null && $paidAmount >= $expectedAmount;
    }

    private function acknowledge(): Response
    {
        return response('TRUE', 200, ['Content-Type' => 'text/plain']);
    }

    private function refuse(): Response
    {
        return response('FALSE', 400, ['Content-Type' => 'text/plain']);
    }
}
