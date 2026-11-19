<?php

declare(strict_types=1);

namespace Core45\Tpay\Services;

use Core45\Tpay\Contracts\TpayClient;
use Core45\Tpay\DTO\TpayTransaction;
use Core45\Tpay\Exceptions\TpayApiException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Tpay Open API over HTTP: OAuth client credentials, then bearer-token REST calls.
 *
 * A 401 is the only status that is retried (once, with a fresh token). 5xx and
 * timeouts are never retried, because create and refund are not idempotent.
 */
final class HttpTpayClient implements TpayClient
{
    /**
     * @var array<int, string>
     */
    private const array SUPPORTED_LANGUAGES = ['en', 'pl', 'de', 'fr', 'ru', 'it', 'es', 'uk'];

    private const int MAX_TEXT_LENGTH = 128;

    private const int TOKEN_EXPIRY_MARGIN = 60;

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
    ): TpayTransaction {
        $payerName = trim($payerName);

        $payer = [
            'email' => $payerEmail,
            // Tpay requires 3 to 255 characters.
            'name' => mb_strlen($payerName) >= 3 ? mb_substr($payerName, 0, 255) : $payerEmail,
        ];

        if ($payerIp !== null && $payerIp !== '') {
            $payer['ip'] = $payerIp;
        }

        if ($payerUserAgent !== null && $payerUserAgent !== '') {
            $payer['userAgent'] = $payerUserAgent;
        }

        $body = [
            'amount' => $this->toMajorUnits($amount),
            'currency' => $currency,
            'description' => mb_substr($description, 0, self::MAX_TEXT_LENGTH),
            'hiddenDescription' => mb_substr($orderReference, 0, self::MAX_TEXT_LENGTH),
            'payer' => $payer,
            'callbacks' => [
                'payerUrls' => ['success' => $successUrl, 'error' => $errorUrl],
                'notification' => ['url' => $notificationUrl],
            ],
        ];

        if ($locale !== null && in_array($locale, self::SUPPORTED_LANGUAGES, true)) {
            $body['lang'] = $locale;
        }

        if ($channelId !== null) {
            $body['pay'] = ['channelId' => $channelId];
        } elseif ($groupId !== null) {
            $body['pay'] = ['groupId' => $groupId];
        }

        $data = $this->call('createTransaction', fn (PendingRequest $request): Response => $request->post($this->url('transactions'), $body));

        return $this->toTransaction($data);
    }

    public function getTransaction(string $transactionId): TpayTransaction
    {
        $this->assertTransactionId($transactionId);

        $data = $this->call('getTransaction', fn (PendingRequest $request): Response => $request->get($this->url('transactions/'.rawurlencode($transactionId))));

        return $this->toTransaction($data);
    }

    public function refund(string $transactionId, ?int $amount = null): bool
    {
        $this->assertTransactionId($transactionId);

        if ($amount !== null && $amount <= 0) {
            throw new TpayApiException('Tpay refund amount must be greater than zero');
        }

        $url = $this->url('transactions/'.rawurlencode($transactionId).'/refunds');

        // An empty JSON object refunds everything. `->post($url, [])` would send `[]`,
        // a JSON array, which is not the documented body.
        $this->call('refund', fn (PendingRequest $request): Response => $amount === null
            ? $request->withBody('{}', 'application/json')->post($url)
            : $request->post($url, ['amount' => $this->toMajorUnits($amount)]));

        return true;
    }

    /**
     * Run an authenticated call, retrying once with a fresh token on a 401.
     *
     * @param  callable(PendingRequest): Response  $send
     * @return array<string, mixed>
     */
    private function call(string $context, callable $send): array
    {
        try {
            $response = $send($this->authorizedRequest());

            if ($response->status() === 401) {
                Cache::forget($this->tokenCacheKey());
                $response = $send($this->authorizedRequest());
            }
        } catch (ConnectionException $exception) {
            throw new TpayApiException('Tpay '.$context.' failed: connection error', httpStatus: null, previous: $exception);
        }

        return $this->decode($response, $context);
    }

    private function authorizedRequest(): PendingRequest
    {
        return Http::withToken($this->accessToken())
            ->acceptJson()
            ->asJson()
            ->timeout($this->timeout());
    }

    private function accessToken(): string
    {
        $key = $this->tokenCacheKey();
        $cached = Cache::get($key);

        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $clientId = (string) config('tpay.client_id');
        $clientSecret = (string) config('tpay.client_secret');

        if ($clientId === '' || $clientSecret === '') {
            throw new TpayApiException('Tpay credentials are not configured');
        }

        try {
            $response = Http::asForm()
                ->acceptJson()
                ->timeout($this->timeout())
                ->post($this->url('oauth/auth'), [
                    'client_id' => $clientId,
                    'client_secret' => $clientSecret,
                ]);
        } catch (ConnectionException $exception) {
            throw new TpayApiException('Tpay authenticate failed: connection error', httpStatus: null, previous: $exception);
        }

        $data = $this->decode($response, 'authenticate');
        $token = $data['access_token'] ?? null;

        if (!is_string($token) || $token === '') {
            throw new TpayApiException('Tpay authenticate returned no access token', httpStatus: $response->status());
        }

        $expiresIn = (int) ($data['expires_in'] ?? 0);

        if ($expiresIn > self::TOKEN_EXPIRY_MARGIN) {
            Cache::put($key, $token, $expiresIn - self::TOKEN_EXPIRY_MARGIN);
        }

        return $token;
    }

    private function assertTransactionId(string $transactionId): void
    {
        if ($transactionId === '') {
            throw new TpayApiException('Tpay transaction id is empty');
        }
    }

    private function tokenCacheKey(): string
    {
        return 'tpay:oauth:'.hash('sha256', $this->baseUrl().'|'.config('tpay.client_id').'|'.config('tpay.client_secret'));
    }

    private function baseUrl(): string
    {
        $sandbox = (bool) config('tpay.sandbox');
        $production = rtrim((string) config('tpay.production_api_url'), '/');
        $sandboxUrl = rtrim((string) config('tpay.sandbox_api_url'), '/');
        $custom = rtrim((string) config('tpay.api_url'), '/');

        if ($custom === '') {
            return $sandbox ? $sandboxUrl : $production;
        }

        if (($sandbox && $custom === $production) || (!$sandbox && $custom === $sandboxUrl)) {
            throw new TpayApiException('TPAY_API_URL points at the other Tpay environment than TPAY_SANDBOX');
        }

        return $custom;
    }

    private function url(string $path): string
    {
        return $this->baseUrl().'/'.$path;
    }

    private function timeout(): int
    {
        return (int) config('tpay.timeout', 10);
    }

    private function toMajorUnits(int $amount): float
    {
        return round($amount / 100, 2);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function toTransaction(array $data): TpayTransaction
    {
        $transaction = TpayTransaction::fromResponse($data);

        if ($transaction->id === '') {
            throw new TpayApiException('Tpay returned no transaction id');
        }

        return $transaction;
    }

    /**
     * Turn a response into an array, or throw with the gateway's own error detail.
     *
     * @return array<string, mixed>
     */
    private function decode(Response $response, string $context): array
    {
        if ($response->successful()) {
            $data = $response->json();

            /** @var array<string, mixed> */
            return is_array($data) ? $data : [];
        }

        $errorCode = $response->json('errors.0.errorCode');
        $errorMessage = $response->json('errors.0.errorMessage');

        $code = is_string($errorCode) && $errorCode !== '' ? $errorCode : null;
        $message = is_string($errorMessage) && $errorMessage !== '' ? $errorMessage : $response->reason();

        // Context, status, code and message only: never the request body or headers.
        Log::error('Tpay API error', [
            'context' => $context,
            'status' => $response->status(),
            'code' => $code,
            'message' => $message,
        ]);

        throw new TpayApiException(
            'Tpay '.$context.' failed: '.$message,
            apiErrorCode: $code,
            httpStatus: $response->status(),
        );
    }
}
