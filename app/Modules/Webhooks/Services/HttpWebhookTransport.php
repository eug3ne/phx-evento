<?php

declare(strict_types=1);

namespace App\Modules\Webhooks\Services;

use App\Modules\Webhooks\Contracts\WebhookTransport;
use Illuminate\Support\Facades\Http;

class HttpWebhookTransport implements WebhookTransport
{
    public function post(string $url, string $body, array $headers): array
    {
        $response = Http::timeout((int) config('evento.webhook_timeout_seconds', 10))
            ->withHeaders($headers)
            ->withBody($body, 'application/json')
            ->post($url);

        return [
            'status' => $response->status(),
            'body' => $response->body(),
        ];
    }
}
