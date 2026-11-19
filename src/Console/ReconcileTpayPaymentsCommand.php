<?php

declare(strict_types=1);

namespace Core45\Tpay\Console;

use App\Enums\OrderStatus;
use App\Models\Order;
use Core45\Payments\Actions\MarkOrderAsPaid;
use Core45\Payments\Enums\PaymentMethodId;
use Core45\Tpay\Contracts\TpayClient;
use Core45\Tpay\DTO\TpayTransaction;
use Core45\Tpay\Exceptions\TpayApiException;
use Core45\Tpay\TpayPaymentMethod;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;

/**
 * Asks Tpay directly about unpaid Tpay orders, for notifications that never arrived.
 */
final class ReconcileTpayPaymentsCommand extends Command
{
    protected $signature = 'tpay:reconcile
        {order? : Order uuid}
        {--hours= : Look-back window in hours, default tpay.reconcile_hours}';

    protected $description = 'Confirm unpaid Tpay orders that Tpay reports as paid (missed notifications)';

    public function handle(TpayClient $client, TpayPaymentMethod $method, MarkOrderAsPaid $markOrderAsPaid): int
    {
        $uuid = $this->argument('order');
        $hours = $this->option('hours');
        $window = is_numeric($hours) ? (int) $hours : (int) config('tpay.reconcile_hours', 72);

        $query = Order::query()
            ->where('paid', false)
            ->where('payment_method_id', PaymentMethodId::Tpay->value)
            ->where('payment_gateway_name', 'tpay');

        if (is_string($uuid) && $uuid !== '') {
            $query->where('uuid', $uuid);
        } else {
            $query->where('created_at', '>=', now()->subHours($window));
        }

        $checked = 0;
        $confirmed = 0;
        $failed = 0;

        foreach ($query->lazyById() as $order) {
            $attempts = $method->attemptsFor($order);

            if ($attempts === []) {
                continue;
            }

            $checked++;

            try {
                if ($this->reconcile($order, $attempts, $client, $method, $markOrderAsPaid)) {
                    $confirmed++;
                }
            } catch (TpayApiException|ConnectionException $exception) {
                $failed++;
                $this->warn(sprintf('Order %s: Tpay request failed (%s)', $order->uuid, $exception::class));
            }
        }

        $this->info(sprintf('Checked %d, confirmed %d, failed %d.', $checked, $confirmed, $failed));

        return self::SUCCESS;
    }

    /**
     * @param  array<string, string>  $attempts  title => transactionId
     */
    private function reconcile(Order $order, array $attempts, TpayClient $client, TpayPaymentMethod $method, MarkOrderAsPaid $markOrderAsPaid): bool
    {
        foreach ($attempts as $transactionId) {
            $transaction = $client->getTransaction($transactionId);

            if (!$this->qualifies($order, $transaction, $method)) {
                continue;
            }

            $title = (string) $transaction->title;
            $this->logLatePayment($order, $title);

            $confirmed = $markOrderAsPaid->handle($order, 'tpay', [
                'payment_gateway_order_id' => $transaction->id,
                'payment_gateway_statement' => $title,
                'data' => [
                    'tpay_payment' => [
                        'title' => $title,
                        'transaction_id' => $transaction->id,
                        'paid_amount' => $transaction->amount,
                        'test_mode' => TpayTransaction::isTestTitle($title),
                    ],
                ],
            ]);

            if ($confirmed) {
                $this->line(sprintf('Order %s confirmed (%s).', $order->uuid, $title));
            }

            return $confirmed;
        }

        return false;
    }

    private function qualifies(Order $order, TpayTransaction $transaction, TpayPaymentMethod $method): bool
    {
        if (!$transaction->isPaid() || $transaction->title === null) {
            return false;
        }

        if ($transaction->amount !== $method->chargeableAmount($order)) {
            return false;
        }

        if ($transaction->orderReference !== $order->uuid) {
            return false;
        }

        if ($transaction->currency !== null && $transaction->currency !== $method->orderCurrency($order)) {
            return false;
        }

        return !(TpayTransaction::isTestTitle($transaction->title) && !config('tpay.sandbox') && !config('tpay.accept_test_notifications'));
    }

    /**
     * A payment that arrives after the order was cancelled or its stock reservation
     * released is still recorded (decision D8), but a person should know.
     */
    private function logLatePayment(Order $order, string $title): void
    {
        $cancelled = in_array($order->status_id, [OrderStatus::CANCELLED, OrderStatus::REFUNDED], true);
        $reservationReleased = $order->stock_reserved_at === null && $order->stock_confirmed_at === null;

        if (!$cancelled && !$reservationReleased) {
            return;
        }

        Log::error('Tpay reconcile: late payment for an order that was cancelled or lost its stock reservation', [
            'order' => $order->uuid,
            'title' => $title,
            'condition' => $cancelled ? 'status_'.($order->status_id?->name ?? 'unknown') : 'reservation_released',
        ]);
    }
}
