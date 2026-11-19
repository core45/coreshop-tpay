<?php

declare(strict_types=1);

namespace Core45\Tpay\Services;

use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Fetches and validates the certificate Tpay signs notifications with.
 *
 * The notification names its own certificate URL (`x5u`), so that URL is attacker
 * input. Three things make it safe to follow: the URL must be exactly the Tpay
 * certificate URL for the configured environment, redirects are never followed, and
 * the certificate must be signed by the Tpay issuing CA bundled with this package.
 * The trust anchor never comes from the network path it authenticates. The certificate
 * must also be a signing leaf: not a CA, with the Digital Signature key usage.
 *
 * A certificate is cached only after it validates, and a failed signature never evicts
 * it: otherwise anyone posting junk signatures could force a download per request. For
 * the same reason a failed download (or a PEM that does not validate) blocks further
 * downloads of that URL for a minute, so junk headers sent while the certificate host
 * is down do not each turn into a request. A rotated certificate is picked up once the
 * cached one leaves the cache (the TTL, two hours by default); Tpay's retry schedule
 * covers that gap.
 */
final class TpayCertificateProvider
{
    private const string PRODUCTION_HOST = 'secure.tpay.com';

    private const string SANDBOX_HOST = 'secure.sandbox.tpay.com';

    private const string CERTIFICATE_FILE = 'notifications-jws.pem';

    private const string CACHE_PREFIX = 'tpay:jws-cert:';

    private const string FAILED_CACHE_PREFIX = 'tpay:jws-cert-failed:';

    /**
     * Seconds a failed download blocks further downloads of the same URL.
     */
    private const int FAILED_DOWNLOAD_TTL = 60;

    /**
     * Whether $url is the one certificate location for the configured environment.
     *
     * An exact string comparison, with no parsing: no parser disagreement (letter
     * case, trailing dots, whitespace, `%`-encoding) between this check and the HTTP
     * client can point the download at another host, and no other file under /x509/
     * is ever fetched.
     */
    public function isTrustedUrl(string $url): bool
    {
        return $url === 'https://'.$this->expectedHost().'/x509/'.self::CERTIFICATE_FILE;
    }

    /**
     * The PEM at $url, if it is a signing leaf issued by the bundled Tpay CA and inside
     * its validity period. Null otherwise.
     */
    public function signingCertificate(string $url): ?string
    {
        if (!$this->isTrustedUrl($url)) {
            return null;
        }

        $key = self::CACHE_PREFIX.sha1($url);
        $cached = Cache::get($key);

        if (is_string($cached)) {
            if ($this->isValidCertificate($cached)) {
                return $cached;
            }

            Cache::forget($key);
        }

        $failedKey = self::FAILED_CACHE_PREFIX.sha1($url);

        if (Cache::has($failedKey)) {
            return null;
        }

        $pem = $this->download($url);

        if ($pem === null || !$this->isValidCertificate($pem)) {
            Cache::put($failedKey, true, self::FAILED_DOWNLOAD_TTL);

            return null;
        }

        Cache::put($key, $pem, (int) config('tpay.jws.certificate_cache_ttl', 7200));

        return $pem;
    }

    private function download(string $url): ?string
    {
        try {
            $response = Http::withoutRedirecting()
                ->timeout((int) config('tpay.timeout', 10))
                ->get($url);
        } catch (HttpClientException|TransferException) {
            return null;
        }

        if ($response->status() !== 200) {
            return null;
        }

        $body = $response->body();

        return $body === '' ? null : $body;
    }

    /**
     * Signed by the first certificate in the CA bundle, inside its validity period, and
     * a non-CA certificate whose key usage includes Digital Signature.
     *
     * openssl_x509_verify() checks the signature against the first certificate in the
     * bundle string only (verified on PHP 8.5 with OpenSSL 3), which is why the bundle
     * keeps the issuing CA first. It checks a signature, not a policy chain; that is
     * enough because the issuer is pinned in the package.
     */
    private function isValidCertificate(string $pem): bool
    {
        $ca = $this->caBundle();

        if ($ca === null || openssl_x509_verify($pem, $ca) !== 1) {
            return false;
        }

        $parsed = openssl_x509_parse($pem);

        if (!is_array($parsed) || !is_int($parsed['validFrom_time_t'] ?? null) || !is_int($parsed['validTo_time_t'] ?? null)) {
            return false;
        }

        $now = now()->getTimestamp();

        if ($now < $parsed['validFrom_time_t'] || $now > $parsed['validTo_time_t']) {
            return false;
        }

        return $this->isSigningLeaf($parsed['extensions'] ?? null);
    }

    /**
     * Whether the extensions describe an end-entity certificate allowed to sign.
     *
     * Both extensions must be present (fail closed): Basic Constraints must not mark it
     * a CA, and Key Usage must include Digital Signature. Both live Tpay signing
     * certificates (sandbox and production, checked 2026-11-19) satisfy both. The values are compared as comma-separated
     * tokens, as openssl_x509_parse() prints them, so `CA:TRUE, pathlen:0` is still a CA.
     */
    private function isSigningLeaf(mixed $extensions): bool
    {
        if (!is_array($extensions)) {
            return false;
        }

        $basicConstraints = $extensions['basicConstraints'] ?? null;
        $keyUsage = $extensions['keyUsage'] ?? null;

        if (!is_string($basicConstraints) || !is_string($keyUsage)) {
            return false;
        }

        return !in_array('CA:TRUE', $this->tokens($basicConstraints), true)
            && in_array('Digital Signature', $this->tokens($keyUsage), true);
    }

    /**
     * @return list<string>
     */
    private function tokens(string $extension): array
    {
        return array_map(trim(...), explode(',', $extension));
    }

    private function caBundle(): ?string
    {
        $path = $this->caPath();

        if (!is_file($path) || !is_readable($path)) {
            return null;
        }

        $contents = file_get_contents($path);

        return is_string($contents) && $contents !== '' ? $contents : null;
    }

    private function caPath(): string
    {
        $configured = config('tpay.jws.ca_path');

        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        $environment = $this->isSandbox() ? 'sandbox' : 'production';

        return __DIR__.'/../../resources/certs/tpay-jws-ca-'.$environment.'.pem';
    }

    private function expectedHost(): string
    {
        return $this->isSandbox() ? self::SANDBOX_HOST : self::PRODUCTION_HOST;
    }

    private function isSandbox(): bool
    {
        return (bool) config('tpay.sandbox', true);
    }
}
