<?php

declare(strict_types=1);

namespace App\Modules\Payments;

use App\Core\Providers\ModuleServiceProvider;
use App\Modules\Payments\Contracts\PaymentIntentGateway;
use App\Modules\Payments\Services\FakePaymentIntentGateway;
use App\Modules\Payments\Services\StripePaymentIntentGateway;

class PaymentsServiceProvider extends ModuleServiceProvider
{
    public function register(): void
    {
        $this->app->bind(PaymentIntentGateway::class, function ($app): PaymentIntentGateway {
            if (
                ! $app->runningUnitTests()
                && (bool) config('evento.stripe_live_enabled', false)
                && (string) config('evento.stripe_secret', '') !== ''
            ) {
                return $app->make(StripePaymentIntentGateway::class);
            }

            return $app->make(FakePaymentIntentGateway::class);
        });
    }

    protected function modulePath(): string
    {
        return __DIR__;
    }
}
