<?php

declare(strict_types=1);

namespace App\Modules\Webhooks;

use App\Core\Providers\ModuleServiceProvider;
use App\Modules\Webhooks\Contracts\WebhookTransport;
use App\Modules\Webhooks\Services\HttpWebhookTransport;
use App\Modules\Webhooks\Services\LocalWebhookTransport;
use Illuminate\Support\Facades\Route;

class WebhooksServiceProvider extends ModuleServiceProvider
{
    public function register(): void
    {
        $this->app->bind(WebhookTransport::class, function ($app): WebhookTransport {
            if (
                ! $app->runningUnitTests()
                && (bool) config('evento.webhook_live_enabled', false)
            ) {
                return $app->make(HttpWebhookTransport::class);
            }

            return $app->make(LocalWebhookTransport::class);
        });
    }

    protected function modulePath(): string
    {
        return __DIR__;
    }

    public function boot(): void
    {
        parent::boot();

        $webRoutesFile = __DIR__.'/web_routes.php';
        if (file_exists($webRoutesFile)) {
            Route::middleware(['web'])->group($webRoutesFile);
        }
    }
}
