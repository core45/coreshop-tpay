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
 * certificate host for the configured environment, redirects are never followed, and
 * the certificate must be signed by the Tpay issuing CA bundled with this package.
 * The trust anchor never comes from the network path it authenticates.
 *
 * A certificate is cached only after it validates, and a failed signature never evicts
 * it: otherwise anyone posting junk signatures could force a download per request. A
 * rotated certificate is picked up once the cached one leaves the cache (the TTL, two
 * hours by default); Tpay's retry schedule covers that gap.
 */
final class TpayCertificateProvider
{
    private const string PRODUCTION_HOST = 'secure.tpay.com';

    private const string SANDBOX_HOST = 'secure.sandbox.tpay.com';

    private const string CACHE_PREFIX = 'tpay:jws-cert:';

    /**
     * Whether $url is an acceptable certificate location for the configured environment.
     *
     * The components are checked one by one, and then the whole string must equal the
     * URL rebuilt from them, so a parser disagreement (backslashes, `%`-encoding,
     * whitespace) between parse_url() and the HTTP client cannot smuggle in another
     * host or path.
     */
    public function isTrustedUrl(string $url): bool
    {
        $parts = parse_url($url);

        if (!is_array($parts)) {
            return false;
        }

        $host = $this->expectedHost();
        $path = $parts['path'] ?? '';

        if (($parts['scheme'] ?? null) !== 'https' || ($parts['host'] ?? null) !== $host) {
            return false;
        }

        foreach (['user', 'pass', 'port', 'query', 'fragment'] as $forbidden) {
            if (array_key_exists($forbidden, $parts)) {
                return false;
            }
        }

        if (!str_starts_with($path, '/x509/') || str_contains($path, '..')) {
            return false;
        }

        return preg_match('#^/x509/[A-Za-z0-9._-]+$#', $path) === 1
            && $url === 'https://'.$host.$path;
    }

    /**
     * The PEM at $url, if it is issued by the bundled Tpay CA and inside its validity
     * period. Null otherwise.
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

        $pem = $this->download($url);

        if ($pem === null || !$this->isValidCertificate($pem)) {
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
     * Signed by the first certificate in the CA bundle, and inside its validity period.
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

        return $now >= $parsed['validFrom_time_t'] && $now <= $parsed['validTo_time_t'];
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
