<?php

declare(strict_types=1);

namespace App\Modules\Payments\Contracts;

interface PaymentIntentGateway
{
    /**
     * @return array{
     *     client_secret: string,
     *     currency: string,
     *     payment_method_options: array,
     *     payment_method_types: array<int, string>
     * }
     */
    public function create(int $amountMinor, string $currency): array;
}
