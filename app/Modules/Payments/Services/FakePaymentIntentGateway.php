<?php

declare(strict_types=1);

namespace App\Modules\Payments\Services;

use App\Modules\Payments\Contracts\PaymentIntentGateway;
use Illuminate\Support\Str;

class FakePaymentIntentGateway implements PaymentIntentGateway
{
    public function create(int $amountMinor, string $currency): array
    {
        return [
            'client_secret' => 'pi_'.Str::random(24).'_secret_'.Str::random(24),
            'currency' => $currency,
            'payment_method_options' => ['card' => ['request_three_d_secure' => 'automatic']],
            'payment_method_types' => ['card'],
        ];
    }
}
