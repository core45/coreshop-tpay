<?php

declare(strict_types=1);

namespace Core45\Tpay;

use Core45\Tpay\Contracts\TpayClient;
use Core45\Tpay\Services\HttpTpayClient;
use Illuminate\Support\ServiceProvider;

final class TpayServiceProvider extends ServiceProvider
{
    public const string WEBHOOK_PATH = 'payment/tpay/webhook';

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/tpay.php', 'tpay');

        $this->app->bind(TpayClient::class, HttpTpayClient::class);
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__.'/../config/tpay.php' => config_path('tpay.php'),
        ], 'tpay-config');
    }
}
