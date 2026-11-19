<?php

declare(strict_types=1);

namespace Core45\Tpay;

use Core45\Payments\Enums\PaymentMethodId;
use Core45\Payments\PaymentMethodRegistry;
use Core45\Tpay\Console\ReconcileTpayPaymentsCommand;
use Core45\Tpay\Contracts\TpayClient;
use Core45\Tpay\Filament\TpayPlugin;
use Core45\Tpay\Services\HttpTpayClient;
use Filament\Panel;
use Illuminate\Support\ServiceProvider;

final class TpayServiceProvider extends ServiceProvider
{
    public const string WEBHOOK_PATH = 'payment/tpay/webhook';

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/tpay.php', 'tpay');

        $this->app->bind(TpayClient::class, HttpTpayClient::class);

        // register(), not boot(): Filament builds its panels during
        // FilamentServiceProvider::boot(), after every provider's register().
        Panel::configureUsing(function (Panel $panel): void {
            if ($panel->getId() === config('payments-core.panel_id', 'admin')) {
                $panel->plugin(TpayPlugin::make());
            }
        });
    }

    public function boot(): void
    {
        // extend() MUST run in boot(), not register(): the registry singleton is bound by
        // PaymentsCoreServiceProvider::register(), and providers load alphabetically, so
        // resolving it earlier would build a throwaway instance (see IngPayServiceProvider).
        $this->app->make(PaymentMethodRegistry::class)->extend(
            PaymentMethodId::Tpay->value,
            TpayPaymentMethod::class,
            [
                'active' => (bool) config('tpay.active'),
                'show_on_frontend' => (bool) config('tpay.show_on_frontend'),
                'pos' => false,
            ],
        );

        $this->publishes([
            __DIR__.'/../config/tpay.php' => config_path('tpay.php'),
        ], 'tpay-config');

        if ($this->app->runningInConsole()) {
            $this->commands([ReconcileTpayPaymentsCommand::class]);
        }

        $this->loadTranslationsFrom(__DIR__.'/../resources/lang', 'tpay');
        $this->loadRoutesFrom(__DIR__.'/../routes/web.php');
    }
}
