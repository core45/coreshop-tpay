<?php

declare(strict_types=1);

namespace Core45\Tpay\Support;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Services\StockService;

/**
 * Decision D8: a payment that arrives after the order was cancelled, refunded or had its
 * stock reservation released is still recorded as paid, but someone has to look at it.
 *
 * Shared by the notification endpoint and the reconcile command so both name the same
 * condition. Read it before MarkOrderAsPaid::handle(), which marks the model paid.
 */
final class LatePaymentCondition
{
    public const string ORDER_CANCELLED = 'order_cancelled';

    public const string ORDER_REFUNDED = 'order_refunded';

    public const string STOCK_RESERVATION_RELEASED = 'stock_reservation_released';

    /**
     * The condition that makes a payment for $order late, or null when it is on time or
     * the order is already paid.
     *
     * With stock reservations disabled (`system-settings.stock-reservation-timeout` = 0)
     * an online order never has `stock_reserved_at` set, so an empty reservation means
     * nothing and is not reported.
     *
     * @return self::ORDER_CANCELLED|self::ORDER_REFUNDED|self::STOCK_RESERVATION_RELEASED|null
     */
    public static function for(Order $order): ?string
    {
        if ($order->paid) {
            return null;
        }

        return match (true) {
            $order->status_id === OrderStatus::CANCELLED => self::ORDER_CANCELLED,
            $order->status_id === OrderStatus::REFUNDED => self::ORDER_REFUNDED,
            self::reservationReleased($order) => self::STOCK_RESERVATION_RELEASED,
            default => null,
        };
    }

    private static function reservationReleased(Order $order): bool
    {
        return $order->stock_reserved_at === null
            && $order->stock_confirmed_at === null
            && app(StockService::class)->isReservationEnabled();
    }
}
