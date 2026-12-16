<?php

declare(strict_types=1);

namespace App\Modules\Webhooks\Services;

use App\Modules\Webhooks\Contracts\WebhookTransport;

class LocalWebhookTransport implements WebhookTransport
{
    public function post(string $url, string $body, array $headers): array
    {
        return [
            'status' => 200,
            'body' => '{"transport":"local-fake"}',
        ];
    }
}
