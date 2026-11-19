<?php

declare(strict_types=1);

namespace Core45\Tpay\DTO;

/**
 * The fields of one Tpay notification, parsed from the exact bytes that were signed.
 *
 * Built from the raw body rather than from request input, so the global input
 * middleware (TrimStrings, ConvertEmptyStringsToNull) can never make the fields acted
 * on differ from the fields the JWS and md5sum covered.
 */
final readonly class TpayNotification
{
    private const string AMOUNT_PATTERN = '/^(\d{1,9})(?:\.(\d{1,2}))?$/D';

    /**
     * @param  array<string, string>  $fields
     */
    public function __construct(public array $fields) {}

    public static function fromRawBody(string $rawBody): self
    {
        parse_str($rawBody, $parsed);

        $fields = [];

        foreach ($parsed as $name => $value) {
            // A bracketed name (`tr_id[]=x`) parses to an array: never a Tpay field.
            if (is_string($value)) {
                $fields[(string) $name] = $value;
            }
        }

        return new self($fields);
    }

    public function isPayment(): bool
    {
        return $this->title() !== null;
    }

    /**
     * `tr_crc`: the order uuid sent as the transaction's hidden description.
     */
    public function orderReference(): ?string
    {
        return $this->field('tr_crc');
    }

    /**
     * `tr_id`: the Tpay transaction title.
     */
    public function title(): ?string
    {
        return $this->field('tr_id');
    }

    /**
     * Upper-cased: Tpay's docs and SDK disagree on letter case.
     */
    public function status(): string
    {
        return strtoupper($this->field('tr_status') ?? '');
    }

    public function isPaid(): bool
    {
        return in_array($this->status(), ['TRUE', 'PAID'], true);
    }

    public function isTest(): bool
    {
        return $this->field('test_mode') === '1' || TpayTransaction::isTestTitle($this->title());
    }

    public function amount(): ?int
    {
        return self::toMinorUnits($this->field('tr_amount'));
    }

    public function paidAmount(): ?int
    {
        return self::toMinorUnits($this->field('tr_paid'));
    }

    public function currency(): ?string
    {
        $currency = $this->field('tr_currency');

        return $currency === null ? null : strtoupper($currency);
    }

    public function channel(): ?string
    {
        return $this->field('tr_channel');
    }

    /**
     * Strict decimal parser: digits, optional dot and one or two decimals. Null for
     * anything else, including signs, exponents, comma decimals and a trailing newline.
     * No float arithmetic, so no rounding.
     */
    public static function toMinorUnits(?string $value): ?int
    {
        if ($value === null || preg_match(self::AMOUNT_PATTERN, $value, $matches) !== 1) {
            return null;
        }

        return ((int) $matches[1]) * 100 + (int) str_pad($matches[2] ?? '', 2, '0');
    }

    /**
     * The field's value, null when absent or empty.
     */
    private function field(string $name): ?string
    {
        $value = $this->fields[$name] ?? '';

        return $value === '' ? null : $value;
    }
}
