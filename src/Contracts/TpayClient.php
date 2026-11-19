<?php

declare(strict_types=1);

namespace Core45\Tpay\Contracts;

use Core45\Tpay\DTO\TpayTransaction;
use Core45\Tpay\Exceptions\TpayApiException;

interface TpayClient
{
    /**
     * @param  int  $amount  Minor units (grosze)
     * @param  string  $orderReference  The order uuid; sent as hiddenDescription
     *
     * @throws TpayApiException
     */
    public function createTransaction(
        int $amount,
        string $currency,
        string $orderReference,
        string $description,
        string $payerEmail,
        string $payerName,
        string $successUrl,
        string $errorUrl,
        string $notificationUrl,
        ?string $locale = null,
        ?int $groupId = null,
        ?int $channelId = null,
        ?string $payerIp = null,
        ?string $payerUserAgent = null,
    ): TpayTransaction;

    /** @throws TpayApiException */
    public function getTransaction(string $transactionId): TpayTransaction;

    /**
     * @param  int|null  $amount  Minor units. Null refunds the whole transaction.
     *
     * @throws TpayApiException
     */
    public function refund(string $transactionId, ?int $amount = null): bool;
}
