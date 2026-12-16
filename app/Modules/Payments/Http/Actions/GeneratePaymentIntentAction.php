<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Actions;

use App\Modules\Payments\Contracts\PaymentIntentGateway;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

class GeneratePaymentIntentAction
{
    public function __construct(
        private readonly PaymentIntentGateway $paymentIntentGateway,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $payload = $request->all();
        $amount = (int) Arr::get($payload, 'data.attributes.amount', $request->query('amount', 1000));
        $currency = strtolower((string) Arr::get(
            $payload,
            'data.attributes.currency',
            $request->query('currency', config('evento.default_currency', 'aud'))
        ));

        try {
            $intent = $this->paymentIntentGateway->create(max(50, $amount), $currency);
        } catch (\Throwable) {
            return response()->json(['message' => 'Error Handling Stripe Payment intent!'], 500);
        }

        return response()->json([
            'data' => [
                'id' => Str::random(15),
                'type' => 'payment_intent',
                'attributes' => [
                    'client_secret' => $intent['client_secret'],
                    'currency' => $intent['currency'],
                    'payment_method_options' => $intent['payment_method_options'],
                    'payment_method_types' => $intent['payment_method_types'],
                ],
            ],
        ]);
    }
}
