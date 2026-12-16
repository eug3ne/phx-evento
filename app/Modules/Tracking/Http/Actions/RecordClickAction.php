<?php

declare(strict_types=1);

namespace App\Modules\Tracking\Http\Actions;

use App\Models\Item;
use App\Modules\Tracking\Services\EventStatisticsManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;

class RecordClickAction
{
    public function __construct(
        private readonly EventStatisticsManager $statisticsManager,
    ) {}

    public function __invoke(int $eventId, Request $request): JsonResponse
    {
        if (! Item::query()->whereKey($eventId)->exists()) {
            return response()->json(['message' => 'Event not found.'], 404);
        }

        $validator = Validator::make($request->all(), [
            'click_id' => ['required', 'string', 'max:255'],
            'occurred_at' => ['required', 'date'],
            'utm_source' => ['nullable', 'string', 'max:255'],
            'utm_medium' => ['nullable', 'string', 'max:255'],
            'utm_campaign' => ['nullable', 'string', 'max:255'],
            'utm_term' => ['nullable', 'string', 'max:255'],
            'utm_content' => ['nullable', 'string', 'max:255'],
            'affiliate_id' => ['nullable', 'integer', 'min:1'],
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $payload = $validator->validated();
        $idempotencyKey = trim((string) $request->header('Idempotency-Key', $payload['click_id']));
        if ($idempotencyKey === '') {
            $idempotencyKey = $payload['click_id'];
        }

        try {
            $result = $this->statisticsManager->recordClick(
                $eventId,
                $payload['click_id'],
                $payload['occurred_at'],
                [
                    'utm_source' => $payload['utm_source'] ?? null,
                    'utm_medium' => $payload['utm_medium'] ?? null,
                    'utm_campaign' => $payload['utm_campaign'] ?? null,
                    'utm_term' => $payload['utm_term'] ?? null,
                    'utm_content' => $payload['utm_content'] ?? null,
                    'affiliate_id' => isset($payload['affiliate_id']) ? (int) $payload['affiliate_id'] : null,
                ],
                'click:'.$eventId.':'.hash('sha256', $idempotencyKey)
            );
        } catch (InvalidArgumentException $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        }

        return response()->json([
            'data' => [
                'event_id' => $eventId,
                'click_id' => $payload['click_id'],
                'duplicate' => ! $result['inserted'],
            ],
        ], $result['inserted'] ? 202 : 200);
    }
}
