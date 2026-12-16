<?php

declare(strict_types=1);

namespace App\Modules\Tracking\Services;

use App\Core\Attribution\MoneyMinorUnits;
use App\Models\EventStatistic;
use App\Models\Item;
use App\Models\Order;
use InvalidArgumentException;

class EventStatisticsManager
{
    public function __construct(
        private readonly AttributionEventLog $eventLog,
    ) {}

    public function incrementForOrder(
        Order $order,
        ?int $eventId = null,
        int $productsSold = 1,
        int $attendeesRegistered = 1
    ): EventStatistic {
        $resolvedEventId = $this->resolveEventId($order, $eventId);
        $orderId = (string) ($order->uuid ?: 'order-'.$order->id);
        $affiliateId = $order->affiliate_id ? (int) $order->affiliate_id : null;

        return $this->append([
            'event_key' => "order:{$orderId}:{$resolvedEventId}",
            'event_id' => $resolvedEventId,
            'type' => 'order',
            'occurred_at' => ($order->created_at ?? now())->toIso8601String(),
            'order_id' => $orderId,
            'click_id' => $order->gclid ?: $order->fbclid,
            'currency' => $this->currencyForEvent($resolvedEventId),
            'gross_minor' => MoneyMinorUnits::fromDecimal((string) $order->total_gross),
            'before_additions_minor' => MoneyMinorUnits::fromDecimal((string) $order->total_before_additions),
            'tax_minor' => MoneyMinorUnits::fromDecimal((string) $order->total_tax),
            'fee_minor' => MoneyMinorUnits::fromDecimal((string) $order->total_fee),
            'products_sold' => max(0, $productsSold),
            'attendees_registered' => max(0, $attendeesRegistered),
            'affiliate_id' => $affiliateId,
            'attribution' => [
                'utm_source' => $order->utm_source,
                'utm_medium' => $order->utm_medium,
                'utm_campaign' => $order->utm_campaign,
                'utm_term' => $order->utm_term,
                'utm_content' => $order->utm_content,
                'affiliate_id' => $affiliateId,
            ],
        ]);
    }

    public function updateForRefund(
        Order $order,
        int|string $refundAmount,
        string $refundId,
        string $occurredAt,
        ?int $eventId = null
    ): EventStatistic {
        $resolvedEventId = $this->resolveEventId($order, $eventId);
        $orderId = (string) ($order->uuid ?: 'order-'.$order->id);
        $refundId = trim($refundId);
        if ($refundId === '') {
            throw new InvalidArgumentException('Refund events require a stable refund ID.');
        }

        return $this->append([
            'event_key' => 'refund:'.hash('sha256', $refundId).":{$resolvedEventId}",
            'event_id' => $resolvedEventId,
            'type' => 'refund',
            'occurred_at' => $occurredAt,
            'order_id' => $orderId,
            'currency' => $this->currencyForEvent($resolvedEventId),
            'amount_minor' => MoneyMinorUnits::fromDecimal($refundAmount),
        ]);
    }

    public function recordClick(
        int $eventId,
        string $clickId,
        string $occurredAt,
        array $attribution,
        ?string $eventKey = null
    ): array {
        if ($eventId <= 0 || trim($clickId) === '') {
            throw new InvalidArgumentException('Click events require a valid event and click ID.');
        }

        return $this->eventLog->append([
            'event_key' => $eventKey ?: 'click:'.$eventId.':'.hash('sha256', $clickId),
            'event_id' => $eventId,
            'type' => 'click',
            'occurred_at' => $occurredAt,
            'click_id' => trim($clickId),
            'attribution' => $attribution,
        ]);
    }

    public function rebuild(int $eventId): EventStatistic
    {
        return $this->eventLog->rebuild($eventId);
    }

    public function decrementForCancelledOrder(
        Order $order,
        string $transitionId,
        string $occurredAt,
        ?int $eventId = null
    ): EventStatistic {
        $resolvedEventId = $this->resolveEventId($order, $eventId);
        $orderId = (string) ($order->uuid ?: 'order-'.$order->id);
        $transitionId = trim($transitionId);
        if ($transitionId === '') {
            throw new InvalidArgumentException('Cancellation events require a stable transition ID.');
        }

        return $this->append([
            'event_key' => 'cancel:'.hash('sha256', $transitionId).":{$resolvedEventId}",
            'event_id' => $resolvedEventId,
            'type' => 'cancel',
            'occurred_at' => $occurredAt,
            'order_id' => $orderId,
        ]);
    }

    public function reactivateOrder(
        Order $order,
        string $transitionId,
        string $occurredAt,
        ?int $eventId = null
    ): EventStatistic {
        $resolvedEventId = $this->resolveEventId($order, $eventId);
        $orderId = (string) ($order->uuid ?: 'order-'.$order->id);
        $transitionId = trim($transitionId);
        if ($transitionId === '') {
            throw new InvalidArgumentException('Reactivation events require a stable transition ID.');
        }

        return $this->append([
            'event_key' => 'reactivate:'.hash('sha256', $transitionId).":{$resolvedEventId}",
            'event_id' => $resolvedEventId,
            'type' => 'reactivate',
            'occurred_at' => $occurredAt,
            'order_id' => $orderId,
        ]);
    }

    private function append(array $event): EventStatistic
    {
        return $this->eventLog->append($event)['statistic'];
    }

    private function resolveEventId(Order $order, ?int $eventId): int
    {
        $resolvedEventId = $eventId ?? (int) ($order->items()->first()?->id ?? 0);
        if ($resolvedEventId <= 0) {
            throw new InvalidArgumentException('Cannot update attribution without a valid event ID.');
        }

        return $resolvedEventId;
    }

    private function currencyForEvent(int $eventId): string
    {
        $eventCurrency = Item::query()->with('user')->find($eventId)?->user?->currency;

        return strtoupper((string) ($eventCurrency ?: config('evento.default_currency', 'AUD')));
    }
}
