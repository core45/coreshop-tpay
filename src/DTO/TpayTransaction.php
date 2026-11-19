<?php

declare(strict_types=1);

namespace Core45\Tpay\DTO;

/**
 * The subset of a Tpay transaction this package acts on.
 */
final readonly class TpayTransaction
{
    public const string TEST_TITLE_PATTERN = '/^TR-[A-Z0-9]+-TST[0-9]+X$/';

    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $id,
        public ?string $title,
        public ?string $status,
        public ?string $paymentUrl,
        public ?int $amount,
        public ?string $currency,
        public ?string $orderReference,
        public array $raw = [],
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromResponse(array $payload): self
    {
        $amount = $payload['amount'] ?? null;
        $currency = $payload['currency'] ?? null;

        return new self(
            id: (string) ($payload['transactionId'] ?? ''),
            title: self::nullableString($payload['title'] ?? null),
            status: self::nullableString($payload['status'] ?? null),
            paymentUrl: self::nullableString($payload['transactionPaymentUrl'] ?? null),
            // Value from our own authenticated API call, so float parsing is acceptable.
            amount: is_numeric($amount) ? (int) round(((float) $amount) * 100) : null,
            currency: is_string($currency) && $currency !== '' ? strtoupper($currency) : null,
            orderReference: self::nullableString($payload['hiddenDescription'] ?? null),
            raw: $payload,
        );
    }

    /**
     * `correct` means paid and accepted.
     */
    public function isPaid(): bool
    {
        return $this->status === 'correct';
    }

    public static function isTestTitle(?string $title): bool
    {
        return $title !== null && preg_match(self::TEST_TITLE_PATTERN, $title) === 1;
    }

    private static function nullableString(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
