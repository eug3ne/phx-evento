<?php

declare(strict_types=1);

use App\Modules\Messaging\Http\Actions\ContactOrganizerAction;
use App\Modules\Messaging\Http\Actions\EmailDeliveryStatsAction;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1')->middleware('api')->group(function (): void {
    Route::post('/email/contact-organizer', ContactOrganizerAction::class)
        ->middleware(['throttle:contact-organizer', 'spam.guard'])
        ->name('email.organizer');

    Route::get('/stats', EmailDeliveryStatsAction::class)
        ->middleware('auth:api')
        ->name('email.stats.index');

    Route::get('/email-deliveries/stats', EmailDeliveryStatsAction::class)
        ->middleware('auth:api')
        ->name('email-deliveries.stats');
});
