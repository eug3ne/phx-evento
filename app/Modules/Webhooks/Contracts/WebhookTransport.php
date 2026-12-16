<?php

declare(strict_types=1);

namespace App\Modules\Webhooks\Contracts;

interface WebhookTransport
{
    /**
     * @param  array<string, string>  $headers
     * @return array{status: int, body: string}
     */
    public function post(string $url, string $body, array $headers): array;
}
