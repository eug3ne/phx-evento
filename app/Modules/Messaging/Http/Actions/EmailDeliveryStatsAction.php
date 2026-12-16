<?php

declare(strict_types=1);

namespace App\Modules\Messaging\Http\Actions;

use App\Modules\Messaging\Services\EmailDeliveryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class EmailDeliveryStatsAction
{
    public function __construct(
        private readonly EmailDeliveryService $emailDeliveryService,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $eventId = $request->query('event_id') ? (int) $request->query('event_id') : null;
        $stats = $this->emailDeliveryService->getDeliveryStats($eventId);

        return response()->json([
            'data' => $stats,
        ]);
    }
}
