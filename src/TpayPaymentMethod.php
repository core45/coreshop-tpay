<?php

declare(strict_types=1);

namespace Core45\Tpay;

use App\Models\Order;
use Core45\Payments\AbstractPaymentMethod;
use Core45\Payments\Contracts\ProcessablePaymentMethodInterface;
use Core45\Payments\Contracts\RefundablePaymentMethodInterface;
use Core45\Payments\Enums\PaymentMethodId;
use Core45\Payments\Support\OrderReturnReference;
use Core45\Tpay\Contracts\TpayClient;
use Core45\Tpay\Exceptions\TpayApiException;
use Illuminate\Http\RedirectResponse;

/**
 * Tpay (Krajowy Integrator Płatności), payment method ID 13.
 *
 * The transaction is created here and the customer is sent to Tpay's hosted panel,
 * where they pick BLIK, card, bank transfer or instalments.
 */
final class TpayPaymentMethod extends AbstractPaymentMethod implements ProcessablePaymentMethodInterface, RefundablePaymentMethodInterface
{
    public function __construct(private readonly TpayClient $client) {}

    public function getId(): int
    {
        return PaymentMethodId::Tpay->value;
    }

    public function getName(): string
    {
        return __('tpay::messages.name');
    }

    public function getRemarks(): string
    {
        return __('tpay::messages.remarks');
    }

    public function isOnline(): bool
    {
        return true;
    }

    public function requiresExternalRedirect(): bool
    {
        return true;
    }

    /**
     * @return array<string>
     */
    public function getSupportedCurrencies(): array
    {
        /** @var array<string> $currencies */
        $currencies = config('tpay.supported_currencies', ['PLN']);

        return $currencies;
    }

    public function processPayment(Order $order): RedirectResponse
    {
        try {
            $this->storeOrderSessionId($order);

            $baseCurrency = strtoupper((string) config('money.defaultCurrency', 'PLN'));

            if ($this->orderCurrency($order) !== $baseCurrency && !$order->total_in_currency) {
                throw new TpayApiException('Foreign-currency order has no total_in_currency to charge.');
            }

            $locale = (string) ($order->locale ?: app()->getLocale());

            $transaction = $this->client->createTransaction(
                amount: $this->chargeableAmount($order),
                currency: $this->orderCurrency($order),
                orderReference: (string) $order->uuid,
                description: __('tpay::messages.transaction_title', ['order' => $order->uuid], $locale),
                payerEmail: (string) $order->contact_email,
                payerName: trim($order->first_name.' '.$order->family_name),
                successUrl: OrderReturnReference::appendTo(route('tpay.return.success'), $order),
                errorUrl: OrderReturnReference::appendTo(route('tpay.return.error'), $order),
                notificationUrl: (string) (config('tpay.notification_url') ?: url(TpayServiceProvider::WEBHOOK_PATH)),
                locale: $locale,
                groupId: $this->configuredId('tpay.group_id'),
                channelId: $this->configuredId('tpay.channel_id'),
                payerIp: request()->ip(),
                payerUserAgent: request()->userAgent(),
            );

            if ($transaction->paymentUrl === null || $transaction->title === null || $transaction->id === '') {
                throw new TpayApiException('Tpay returned a transaction without a payment URL or title.');
            }

            $data = (array) $order->data;
            $tpayData = is_array($data['tpay'] ?? null) ? $data['tpay'] : [];
            $transactions = is_array($tpayData['transactions'] ?? null) ? $tpayData['transactions'] : [];
            $transactions[$transaction->title] = $transaction->id;
            $tpayData['transactions'] = $transactions;
            $data['tpay'] = $tpayData;

            $order->payment_gateway_name = 'tpay';
            $order->payment_gateway_order_id = $transaction->id;
            $order->data = $data;
            $order->save();

            return new RedirectResponse($transaction->paymentUrl);
        } catch (\Exception $e) {
            return $this->handleError($e, 'TpayPaymentMethod->processPayment', $order);
        }
    }

    /**
     * The amount to charge, in the smallest unit of the order's own currency.
     *
     * `orders.total` is in the shop's BASE currency; a foreign-currency order keeps the
     * charged amount in `total_in_currency`.
     */
    public function chargeableAmount(Order $order): int
    {
        $base = strtoupper((string) config('money.defaultCurrency', 'PLN'));

        if ($order->currency_code && strtoupper((string) $order->currency_code) !== $base && $order->total_in_currency) {
            return (int) $order->total_in_currency;
        }

        return (int) $order->total;
    }

    public function orderCurrency(Order $order): string
    {
        return strtoupper((string) ($order->currency_code ?: config('money.defaultCurrency', 'PLN')));
    }

    /**
     * Whether a test-mode notification or transaction may confirm an order: always in the
     * sandbox, in production only when explicitly allowed.
     */
    public function acceptsTestPayments(): bool
    {
        return (bool) config('tpay.sandbox', true) || (bool) config('tpay.accept_test_notifications', false);
    }

    /**
     * Payment attempts this shop started, keyed by Tpay transaction title.
     *
     * @return array<string, string> title => transactionId
     */
    public function attemptsFor(Order $order): array
    {
        $attempts = ((array) $order->data)['tpay']['transactions'] ?? [];

        return is_array($attempts) ? array_map(strval(...), $attempts) : [];
    }

    /**
     * @return array<string, mixed>
     */
    protected function extractGatewayErrorData(\Exception $e): array
    {
        if (!$e instanceof TpayApiException) {
            return [];
        }

        return [
            'tpay_error_code' => $e->apiErrorCode,
            'tpay_http_status' => $e->httpStatus,
        ];
    }

    /**
     * Refund against the Tpay transaction recorded when the payment was confirmed.
     *
     * A full refund sends no amount. A partial refund needs the order charged in the shop
     * base currency, because the shared action caps the amount at `orders.total`.
     *
     * @throws TpayApiException
     */
    public function refund(Order $order, int $amount): bool
    {
        $transactionId = $this->paidTransactionId($order);

        if ($transactionId === null) {
            return false;
        }

        if ($amount >= (int) $order->total) {
            return $this->client->refund($transactionId);
        }

        $baseCurrency = strtoupper((string) config('money.defaultCurrency', 'PLN'));

        if ($this->orderCurrency($order) !== $baseCurrency || $this->chargeableAmount($order) !== (int) $order->total) {
            throw new TpayApiException('Partial refunds are available only for orders charged in the shop base currency.');
        }

        return $this->client->refund($transactionId, $amount);
    }

    public function canRefund(Order $order): bool
    {
        return $order->paid && $this->paidTransactionId($order) !== null;
    }

    private function paidTransactionId(Order $order): ?string
    {
        $payment = ((array) $order->data)['tpay_payment'] ?? null;
        $transactionId = is_array($payment) ? ($payment['transaction_id'] ?? null) : null;

        return is_string($transactionId) && $transactionId !== '' ? $transactionId : null;
    }

    private function configuredId(string $key): ?int
    {
        $value = config($key);

        return is_numeric($value) ? (int) $value : null;
    }
}
