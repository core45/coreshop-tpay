<?php

declare(strict_types=1);

namespace Core45\Tpay\Console;

use App\Models\Order;
use Core45\Payments\Actions\MarkOrderAsPaid;
use Core45\Payments\Enums\PaymentMethodId;
use Core45\Tpay\Contracts\TpayClient;
use Core45\Tpay\DTO\TpayTransaction;
use Core45\Tpay\Exceptions\TpayApiException;
use Core45\Tpay\Support\LatePaymentCondition;
use Core45\Tpay\TpayPaymentMethod;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Asks Tpay directly about unpaid Tpay orders, for notifications that never arrived.
 *
 * Only the payment attempts the host recorded are queried (only recorded attempts can confirm an order), and a
 * transaction confirms an order only when its id and title are those of the attempt.
 */
final class ReconcileTpayPaymentsCommand extends Command
{
    private const string GATEWAY = 'tpay';

    protected $signature = 'tpay:reconcile
        {order? : Order uuid}
        {--hours= : Look-back window in hours, default tpay.reconcile_hours}';

    protected $description = 'Confirm unpaid Tpay orders that Tpay reports as paid (missed notifications)';

    private int $confirmed = 0;

    public function handle(TpayClient $client, TpayPaymentMethod $method, MarkOrderAsPaid $markOrderAsPaid): int
    {
        $uuid = $this->argument('order');
        $hours = $this->option('hours');
        $window = is_numeric($hours) ? (int) $hours : (int) config('tpay.reconcile_hours', 72);

        /** @var class-string<Order> $model */
        $model = config('payments-core.order_model', Order::class);

        $query = $model::query()
            ->where('paid', false)
            ->where('payment_method_id', PaymentMethodId::Tpay->value)
            ->where('payment_gateway_name', self::GATEWAY);

        if (is_string($uuid) && $uuid !== '') {
            $query->where('uuid', $uuid);
        } else {
            $query->where('created_at', '>=', now()->subHours($window));
        }

        $checked = 0;
        $failed = 0;
        $this->confirmed = 0;

        foreach ($query->lazyById() as $order) {
            $attempts = $method->attemptsFor($order);

            if ($attempts === []) {
                continue;
            }

            $checked++;

            // One order's failure, whatever it is, must not stop the others.
            try {
                $this->reconcile($order, $attempts, $client, $method, $markOrderAsPaid);
            } catch (\Throwable $exception) {
                report($exception);
                $failed++;

                // A TpayApiException message carries no secrets; any other message may
                // hold query bindings, so it goes to the log through report() only.
                $this->warn(sprintf(
                    'Order %s: reconcile failed (%s)',
                    $order->uuid,
                    $exception instanceof TpayApiException ? $exception->getMessage() : $exception::class.', see the log',
                ));
            }
        }

        $this->info(sprintf('Checked %d, confirmed %d, failed %d.', $checked, $this->confirmed, $failed));

        return self::SUCCESS;
    }

    /**
     * Examine every recorded attempt. The first one that qualifies confirms the order;
     * any later one that also qualifies is a second payment the merchant has to refund.
     *
     * @param  array<string, string>  $attempts  title => transactionId
     */
    private function reconcile(Order $order, array $attempts, TpayClient $client, TpayPaymentMethod $method, MarkOrderAsPaid $markOrderAsPaid): void
    {
        $paidTitle = null;
        $orderPaid = false;

        foreach ($attempts as $recordedTitle => $transactionId) {
            // PHP turns numeric-string array keys into integers.
            $recordedTitle = (string) $recordedTitle;
            $transaction = $client->getTransaction($transactionId);

            if (!$transaction->isPaid()) {
                continue;
            }

            $reason = $this->rejectionReason($order, $transaction, $recordedTitle, $transactionId, $method);

            if ($reason !== null) {
                $this->logRejectedPayment($order, $transaction, $recordedTitle, $reason, $method);

                continue;
            }

            if ($orderPaid) {
                if ($recordedTitle !== $paidTitle) {
                    $this->logSecondPayment($order, $paidTitle, $recordedTitle);
                }

                continue;
            }

            $orderPaid = true;

            // Read before handle(), which marks the model paid; reported only once it records.
            $latePaymentCondition = LatePaymentCondition::for($order);

            if ($markOrderAsPaid->handle($order, self::GATEWAY, $this->gatewayData($transaction, $recordedTitle, $transactionId))) {
                $this->logLatePayment($order, $recordedTitle, $latePaymentCondition);
                $paidTitle = $recordedTitle;
                $this->confirmed++;
                $this->line(sprintf('Order %s confirmed (%s).', $order->uuid, $recordedTitle));

                continue;
            }

            $paidTitle = $this->alreadyPaidTitle($order);

            if ($paidTitle === $recordedTitle) {
                Log::info('Tpay reconcile: order already paid by the same transaction', [
                    'order' => $order->uuid,
                    'title' => $recordedTitle,
                ]);
                $this->line(sprintf('Order %s was already paid (%s).', $order->uuid, $recordedTitle));

                continue;
            }

            $this->logSecondPayment($order, $paidTitle, $recordedTitle);
        }
    }

    /**
     * Why a paid transaction cannot confirm the order, or null when it can.
     */
    private function rejectionReason(Order $order, TpayTransaction $transaction, string $recordedTitle, string $transactionId, TpayPaymentMethod $method): ?string
    {
        return match (true) {
            $transaction->id !== $transactionId || $transaction->title !== $recordedTitle => 'not_the_recorded_attempt',
            $transaction->amount !== $method->chargeableAmount($order) => 'amount_mismatch',
            $transaction->orderReference !== $order->uuid => 'reference_mismatch',
            $transaction->currency !== null && $transaction->currency !== $method->orderCurrency($order) => 'currency_mismatch',
            TpayTransaction::isTestTitle($recordedTitle) && !$method->acceptsTestPayments() => 'test_transaction',
            default => null,
        };
    }

    /**
     * The same payment record the webhook writes, with the RECORDED id and title.
     *
     * @return array{payment_gateway_order_id: string, payment_gateway_statement: string, data: array{tpay_payment: array{title: string, transaction_id: string, paid_amount: int|null, test_mode: bool}}}
     */
    private function gatewayData(TpayTransaction $transaction, string $title, string $transactionId): array
    {
        return [
            'payment_gateway_order_id' => $transactionId,
            'payment_gateway_statement' => $title,
            'data' => [
                'tpay_payment' => [
                    'title' => $title,
                    'transaction_id' => $transactionId,
                    'paid_amount' => $transaction->amount,
                    'test_mode' => TpayTransaction::isTestTitle($title),
                ],
            ],
        ];
    }

    /**
     * handle() does not sync the model when it returns early, and a notification may
     * have paid the order after this run read it, so re-read the row.
     */
    private function alreadyPaidTitle(Order $order): ?string
    {
        $order->refresh();

        $payment = ((array) $order->data)['tpay_payment'] ?? null;

        return is_array($payment) && is_string($payment['title'] ?? null) ? $payment['title'] : null;
    }

    private function logRejectedPayment(Order $order, TpayTransaction $transaction, string $recordedTitle, string $reason, TpayPaymentMethod $method): void
    {
        $expectedAmount = $method->chargeableAmount($order);
        $currency = $method->orderCurrency($order);

        Log::error('Tpay reconcile: paid transaction does not match the order, not marked paid', [
            'order' => $order->uuid,
            'title' => $recordedTitle,
            'reason' => $reason,
            'expected_amount' => $expectedAmount,
            'received_amount' => $transaction->amount,
        ]);

        $this->warn(sprintf(
            'Order %s: paid transaction %s not accepted (%s, expected %s, received %s).',
            $order->uuid,
            $recordedTitle,
            $reason,
            $this->formatMinor($expectedAmount, $currency),
            $transaction->amount === null ? 'none' : $this->formatMinor($transaction->amount, $currency),
        ));
    }

    private function formatMinor(int $minor, string $currency): string
    {
        return number_format($minor / 100, 2, ',', ' ').' '.$currency;
    }

    private function logSecondPayment(Order $order, ?string $paidTitle, string $newTitle): void
    {
        Log::critical('Tpay reconcile: second payment for an already-paid order, refund it in the Tpay panel', [
            'order' => $order->uuid,
            'paid_title' => $paidTitle,
            'new_title' => $newTitle,
        ]);

        $this->error(sprintf(
            'Order %s: second payment %s for an order already paid by %s, refund it in the Tpay panel.',
            $order->uuid,
            $newTitle,
            $paidTitle ?? 'an unknown transaction',
        ));
    }

    /**
     * A late payment is still recorded, but someone has to look at it.
     */
    private function logLatePayment(Order $order, string $title, ?string $condition): void
    {
        if ($condition === null) {
            return;
        }

        Log::error('Tpay reconcile: late payment recorded as paid, check the order and its stock', [
            'order' => $order->uuid,
            'title' => $title,
            'condition' => $condition,
        ]);
    }
}
