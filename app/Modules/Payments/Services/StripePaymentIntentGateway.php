<?php

declare(strict_types=1);

namespace App\Modules\Payments\Services;

use App\Modules\Payments\Contracts\PaymentIntentGateway;
use Stripe\StripeClient;

class StripePaymentIntentGateway implements PaymentIntentGateway
{
    public function create(int $amountMinor, string $currency): array
    {
        $paymentIntent = (new StripeClient((string) config('evento.stripe_secret')))
            ->paymentIntents
            ->create([
                'amount' => max(50, $amountMinor),
                'currency' => $currency,
                'automatic_payment_methods' => ['enabled' => true],
            ]);

        return [
            'client_secret' => (string) $paymentIntent->client_secret,
            'currency' => (string) $paymentIntent->currency,
            'payment_method_options' => (array) $paymentIntent->payment_method_options,
            'payment_method_types' => (array) $paymentIntent->payment_method_types,
        ];
    }
}
