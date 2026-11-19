<?php

declare(strict_types=1);

namespace Core45\Tpay\Exceptions;

/**
 * A Tpay API call failed.
 *
 * Carries the gateway's own error code and message, and distinguishes permanent
 * failures (bad credentials, validation) from transient ones worth retrying.
 */
final class TpayApiException extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?string $apiErrorCode = null,
        public readonly ?int $httpStatus = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public function isRetryable(): bool
    {
        return $this->httpStatus !== null && $this->httpStatus >= 500;
    }
}
