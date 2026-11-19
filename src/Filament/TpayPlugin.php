<?php

declare(strict_types=1);

namespace Core45\Tpay\Filament;

use Filament\Contracts\Plugin;
use Filament\Panel;

/**
 * Registers Tpay's admin surface into a Filament panel.
 *
 * Self-registers from the service provider via Panel::configureUsing(), so installing
 * the package needs no edit to AdminPanelProvider. The shared payment-methods overview
 * page and the shared refund action pick this gateway up on their own.
 */
final class TpayPlugin implements Plugin
{
    public static function make(): self
    {
        return new self;
    }

    public function getId(): string
    {
        return 'coreshop-tpay';
    }

    public function register(Panel $panel): void
    {
        //
    }

    public function boot(Panel $panel): void
    {
        //
    }
}
