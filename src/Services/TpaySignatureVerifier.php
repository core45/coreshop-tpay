<?php

declare(strict_types=1);

namespace Core45\Tpay\Services;

use Illuminate\Http\Request;
use JsonException;

/**
 * Verifies an inbound Tpay notification.
 *
 * Two independent checks, both required by the webhook:
 *
 * - the JWS in `X-JWS-Signature` (RFC 7515, detached payload, RS256) over the raw
 *   request body, signed by a certificate the Tpay CA issued;
 * - the `md5sum` field, md5(id . tr_id . tr_amount . tr_crc . securityCode).
 *
 * This is the only thing between a stranger's request and an order being marked paid,
 * so every step fails closed and nothing throws: a malformed header is just "invalid".
 */
final readonly class TpaySignatureVerifier
{
    private const string HEADER = 'X-JWS-Signature';

    private const string BASE64URL_PATTERN = '/^[A-Za-z0-9_-]+$/';

    /**
     * `D`: without it `$` also matches before a trailing newline, and `(float)` ignores
     * that newline.
     */
    private const string PLAIN_AMOUNT_PATTERN = '/^\d+(\.\d{1,2})?$/D';

    public function __construct(private TpayCertificateProvider $certificates) {}

    /**
     * JWS check over the raw request body.
     */
    public function hasValidSignature(Request $request): bool
    {
        return $this->isValidJws($request->getContent(), $request->headers->get(self::HEADER));
    }

    public function isValidJws(string $rawBody, ?string $header): bool
    {
        if ($header === null || $header === '') {
            return false;
        }

        $parts = explode('.', $header);

        // Detached payload: `protected..signature`. A non-empty middle part would be a
        // payload of the sender's choosing instead of the body we actually received.
        if (count($parts) !== 3 || $parts[1] !== ''
            || preg_match(self::BASE64URL_PATTERN, $parts[0]) !== 1
            || preg_match(self::BASE64URL_PATTERN, $parts[2]) !== 1) {
            return false;
        }

        $protected = $this->decodeProtectedHeader($parts[0]);

        if ($protected === null || !$this->isSupportedHeader($protected)) {
            return false;
        }

        /** @var string $certificateUrl checked by isSupportedHeader() */
        $certificateUrl = $protected['x5u'];
        $pem = $this->certificates->signingCertificate($certificateUrl);

        if ($pem === null) {
            return false;
        }

        $publicKey = openssl_pkey_get_public($pem);

        if ($publicKey === false) {
            return false;
        }

        $details = openssl_pkey_get_details($publicKey);

        if ($details === false || ($details['type'] ?? null) !== OPENSSL_KEYTYPE_RSA) {
            return false;
        }

        $payload = rtrim(strtr(base64_encode($rawBody), '+/', '-_'), '=');
        $signature = base64_decode(strtr($parts[2], '-_', '+/'), true);

        return $signature !== false
            && openssl_verify($parts[0].'.'.$payload, $signature, $publicKey, OPENSSL_ALGO_SHA256) === 1;
    }

    /**
     * md5sum and merchant-id check over parsed notification fields.
     *
     * @param  array<string, mixed>  $fields  parsed from the signed raw body; non-string values are refused
     */
    public function hasValidChecksum(array $fields): bool
    {
        $securityCode = (string) config('tpay.security_code');

        // An unconfigured shop must never accept a notification: with an empty code the
        // expected checksum is computable by anyone.
        if ($securityCode === '') {
            return false;
        }

        $values = [];

        foreach (['id', 'tr_id', 'tr_amount', 'tr_crc', 'md5sum'] as $name) {
            $value = $fields[$name] ?? null;

            if (!is_string($value) || $value === '') {
                return false;
            }

            $values[$name] = $value;
        }

        $merchantId = (string) config('tpay.merchant_id');

        if ($merchantId !== '' && !hash_equals($merchantId, $values['id'])) {
            return false;
        }

        // Tpay's SDK hashes the amount formatted with two decimals; accept the posted
        // form too, in case the notification already carries exactly what was hashed.
        // Only a plain decimal is reformatted: a float cast would also turn `2.5e2` or
        // ` 250` into an amount that matches the hashed one.
        $amounts = [$values['tr_amount']];

        if (preg_match(self::PLAIN_AMOUNT_PATTERN, $values['tr_amount']) === 1) {
            $amounts[] = number_format((float) $values['tr_amount'], 2, '.', '');
        }

        foreach (array_unique($amounts) as $amount) {
            $expected = md5($values['id'].$values['tr_id'].$amount.$values['tr_crc'].$securityCode);

            if (hash_equals($expected, $values['md5sum'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<mixed>|null
     */
    private function decodeProtectedHeader(string $encoded): ?array
    {
        $json = base64_decode(strtr($encoded, '-_', '+/'), true);

        if ($json === false) {
            return null;
        }

        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * RS256 with a certificate URL, and none of the parameters that change how the
     * signature is computed (`crit`, `b64`): this verifier implements neither.
     *
     * @param  array<mixed>  $protected
     */
    private function isSupportedHeader(array $protected): bool
    {
        return ($protected['alg'] ?? null) === 'RS256'
            && is_string($protected['x5u'] ?? null)
            && !array_key_exists('crit', $protected)
            && !array_key_exists('b64', $protected);
    }
}
