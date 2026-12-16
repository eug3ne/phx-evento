<?php

declare(strict_types=1);

namespace App\Core\Attribution;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Pure deterministic replay of append-only click, order, refund, and status events.
 */
final class AttributionEngine
{
    /**
     * @param  array<int, array<string, mixed>>  $events
     * @return array<string, mixed>
     */
    public function replay(int $eventId, array $events): array
    {
        $events = $this->normalizeAndDeduplicate($eventId, $events);
        usort($events, static fn (array $left, array $right): int => [
            $left['occurred_at'],
            $left['event_key'],
        ] <=> [
            $right['occurred_at'],
            $right['event_key'],
        ]);

        $clicks = [];
        $orders = [];
        $refunds = [];
        $statusEvents = [];

        foreach ($events as $event) {
            if ($event['type'] === 'click') {
                $clickId = $event['click_id'];
                if (! isset($clicks[$clickId])) {
                    $clicks[$clickId] = $event;
                }

                continue;
            }

            if ($event['type'] === 'order') {
                $orderId = $event['order_id'];
                if (isset($orders[$orderId]) && $orders[$orderId] !== $event) {
                    throw new InvalidArgumentException("Conflicting order events for order '{$orderId}'.");
                }
                $orders[$orderId] = $event;

                continue;
            }

            if ($event['type'] === 'refund') {
                $refunds[$event['order_id']][] = $event;

                continue;
            }

            $statusEvents[$event['order_id']][] = $event;
        }

        $snapshot = [
            'event_id' => $eventId,
            'currency' => null,
            'totals' => $this->emptyTotals(),
            'daily' => [],
            'attribution' => [],
            'affiliates' => [],
        ];

        foreach ($events as $event) {
            if ($event['type'] !== 'click') {
                continue;
            }

            $date = substr($event['occurred_at'], 0, 10);
            $this->daily($snapshot, $date)['clicks']++;
            $snapshot['totals']['clicks']++;

            $attribution = $this->attributionValues($event['attribution']);
            $group = &$this->attributionGroup($snapshot, $attribution);
            $group['clicks']++;
            unset($group);
        }

        foreach ($orders as $orderId => $order) {
            $currency = $order['currency'];
            if ($snapshot['currency'] !== null && $snapshot['currency'] !== $currency) {
                throw new InvalidArgumentException('All money events for one event must use the same currency.');
            }
            $snapshot['currency'] = $currency;

            $orderRefunds = $refunds[$orderId] ?? [];
            $refundedMinor = 0;
            foreach ($orderRefunds as $refund) {
                if ($refund['currency'] !== $currency) {
                    throw new InvalidArgumentException("Refund currency does not match order '{$orderId}'.");
                }
                $refundedMinor += $refund['amount_minor'];
            }
            if ($refundedMinor > $order['gross_minor']) {
                throw new InvalidArgumentException("Refunds exceed the original amount for order '{$orderId}'.");
            }

            $isCancelled = false;
            foreach ($statusEvents[$orderId] ?? [] as $statusEvent) {
                $isCancelled = $statusEvent['type'] === 'cancel';
            }

            $orderDate = substr($order['occurred_at'], 0, 10);
            $orderDaily = &$this->daily($snapshot, $orderDate);
            $orderDaily['orders_created']++;
            $snapshot['totals']['orders_created']++;

            if ($isCancelled) {
                $orderDaily['orders_cancelled']++;
                $snapshot['totals']['orders_cancelled']++;
            } else {
                $orderDaily['products_sold'] += $order['products_sold'];
                $orderDaily['attendees_registered'] += $order['attendees_registered'];
                $orderDaily['sales_total_gross_minor'] += $order['gross_minor'];
                $orderDaily['sales_total_before_additions_minor'] += $order['before_additions_minor'];
                $orderDaily['total_tax_minor'] += $order['tax_minor'];
                $orderDaily['total_fee_minor'] += $order['fee_minor'];

                $snapshot['totals']['products_sold'] += $order['products_sold'];
                $snapshot['totals']['attendees_registered'] += $order['attendees_registered'];
                $snapshot['totals']['sales_total_gross_minor'] += $order['gross_minor'];
                $snapshot['totals']['sales_total_before_additions_minor'] += $order['before_additions_minor'];
                $snapshot['totals']['total_tax_minor'] += $order['tax_minor'];
                $snapshot['totals']['total_fee_minor'] += $order['fee_minor'];

                $attribution = $this->resolveAttribution($order, $clicks);
                $group = &$this->attributionGroup($snapshot, $attribution);
                $group['orders_count']++;
                $group['gross_minor'] += $order['gross_minor'];
                $group['refunded_minor'] += $refundedMinor;
                unset($group);

                $affiliateId = $attribution['affiliate_id'];
                if ($affiliateId !== null) {
                    $snapshot['affiliates'][$affiliateId] ??= [
                        'orders_count' => 0,
                        'gross_minor' => 0,
                    ];
                    $snapshot['affiliates'][$affiliateId]['orders_count']++;
                    $snapshot['affiliates'][$affiliateId]['gross_minor'] += $order['gross_minor'];
                }
            }
            unset($orderDaily);

            $snapshot['totals']['total_refunded_minor'] += $refundedMinor;
            foreach ($orderRefunds as $refund) {
                $refundDate = substr($refund['occurred_at'], 0, 10);
                $this->daily($snapshot, $refundDate)['total_refunded_minor'] += $refund['amount_minor'];
            }
        }

        if ($snapshot['currency'] === null) {
            $snapshot['currency'] = 'AUD';
        }

        ksort($snapshot['daily']);
        ksort($snapshot['attribution']);
        ksort($snapshot['affiliates']);

        return $snapshot;
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    public function canonicalJson(array $snapshot): string
    {
        return json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param  array<int, array<string, mixed>>  $events
     * @return array<int, array<string, mixed>>
     */
    private function normalizeAndDeduplicate(int $eventId, array $events): array
    {
        $unique = [];

        foreach ($events as $event) {
            if (! is_array($event)) {
                throw new InvalidArgumentException('Attribution events must be arrays.');
            }
            if ((int) ($event['event_id'] ?? 0) !== $eventId) {
                throw new InvalidArgumentException('All replay events must belong to the requested event.');
            }

            $event = $this->normalizeEvent($event);
            $key = $event['event_key'];
            if (isset($unique[$key]) && $unique[$key] !== $event) {
                throw new InvalidArgumentException("Conflicting payloads use event key '{$key}'.");
            }
            $unique[$key] = $event;
        }

        return array_values($unique);
    }

    /**
     * @param  array<string, mixed>  $event
     * @return array<string, mixed>
     */
    private function normalizeEvent(array $event): array
    {
        $type = (string) ($event['type'] ?? '');
        $eventKey = trim((string) ($event['event_key'] ?? ''));
        if ($eventKey === '' || ! in_array($type, ['click', 'order', 'refund', 'cancel', 'reactivate'], true)) {
            throw new InvalidArgumentException('Attribution event key and supported type are required.');
        }

        $normalized = [
            'event_key' => $eventKey,
            'type' => $type,
            'event_id' => (int) $event['event_id'],
            'occurred_at' => self::normalizeTimestamp($event['occurred_at'] ?? null),
        ];

        if ($type === 'click') {
            $clickId = trim((string) ($event['click_id'] ?? ''));
            if ($clickId === '') {
                throw new InvalidArgumentException('Click events require a click_id.');
            }
            $normalized['click_id'] = $clickId;
            $normalized['attribution'] = $this->attributionValues($event['attribution'] ?? []);

            return $normalized;
        }

        $orderId = trim((string) ($event['order_id'] ?? ''));
        if ($orderId === '') {
            throw new InvalidArgumentException("{$type} events require an order_id.");
        }
        $normalized['order_id'] = $orderId;

        if ($type === 'order') {
            $currency = strtoupper((string) ($event['currency'] ?? 'AUD'));
            if (! preg_match('/^[A-Z]{3}$/', $currency)) {
                throw new InvalidArgumentException('Money events require a three-letter currency code.');
            }

            $normalized += [
                'currency' => $currency,
                'gross_minor' => self::nonNegativeInt($event['gross_minor'] ?? null, 'gross_minor'),
                'before_additions_minor' => self::nonNegativeInt($event['before_additions_minor'] ?? 0, 'before_additions_minor'),
                'tax_minor' => self::nonNegativeInt($event['tax_minor'] ?? 0, 'tax_minor'),
                'fee_minor' => self::nonNegativeInt($event['fee_minor'] ?? 0, 'fee_minor'),
                'products_sold' => self::nonNegativeInt($event['products_sold'] ?? 1, 'products_sold'),
                'attendees_registered' => self::nonNegativeInt($event['attendees_registered'] ?? 1, 'attendees_registered'),
                'affiliate_id' => isset($event['affiliate_id']) ? (int) $event['affiliate_id'] : null,
                'click_id' => isset($event['click_id']) ? trim((string) $event['click_id']) : null,
                'attribution' => $this->attributionValues($event['attribution'] ?? []),
            ];
        } elseif ($type === 'refund') {
            $currency = strtoupper((string) ($event['currency'] ?? 'AUD'));
            if (! preg_match('/^[A-Z]{3}$/', $currency)) {
                throw new InvalidArgumentException('Money events require a three-letter currency code.');
            }
            $normalized += [
                'currency' => $currency,
                'amount_minor' => self::nonNegativeInt($event['amount_minor'] ?? null, 'amount_minor'),
            ];
            if ($normalized['amount_minor'] <= 0) {
                throw new InvalidArgumentException('Refund amount must be greater than zero.');
            }
        }

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $attribution
     * @return array{utm_source: ?string, utm_medium: ?string, utm_campaign: ?string, utm_term: ?string, utm_content: ?string, affiliate_id: ?int}
     */
    private function attributionValues(array $attribution): array
    {
        $values = [];
        foreach (['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content'] as $key) {
            $value = isset($attribution[$key]) ? trim((string) $attribution[$key]) : '';
            $values[$key] = $value === '' ? null : $value;
        }
        $values['affiliate_id'] = isset($attribution['affiliate_id']) ? (int) $attribution['affiliate_id'] : null;

        return $values;
    }

    /**
     * @param  array<string, mixed>  $order
     * @param  array<string, array<string, mixed>>  $clicks
     * @return array<string, mixed>
     */
    private function resolveAttribution(array $order, array $clicks): array
    {
        if ($order['click_id'] !== null && isset($clicks[$order['click_id']])) {
            $clickAttribution = $clicks[$order['click_id']]['attribution'];
            $attribution = array_replace($clickAttribution, array_filter(
                $order['attribution'],
                static fn (mixed $value): bool => $value !== null
            ));

            if ($attribution['affiliate_id'] === null) {
                $attribution['affiliate_id'] = $order['affiliate_id'];
            }

            return $attribution;
        }

        return array_replace(
            $order['attribution'],
            ['affiliate_id' => $order['attribution']['affiliate_id'] ?? $order['affiliate_id']]
        );
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @return array<string, int>
     */
    private function &daily(array &$snapshot, string $date): array
    {
        if (! isset($snapshot['daily'][$date])) {
            $snapshot['daily'][$date] = ['date' => $date] + $this->emptyTotals();
            $snapshot['daily'][$date]['clicks'] = 0;
        }

        return $snapshot['daily'][$date];
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $attribution
     * @return array<string, int|null>
     */
    private function &attributionGroup(array &$snapshot, array $attribution): array
    {
        $key = json_encode([
            $attribution['utm_source'],
            $attribution['utm_medium'],
            $attribution['utm_campaign'],
            $attribution['utm_term'],
            $attribution['utm_content'],
            $attribution['affiliate_id'],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if (! isset($snapshot['attribution'][$key])) {
            $snapshot['attribution'][$key] = $attribution + [
                'clicks' => 0,
                'orders_count' => 0,
                'gross_minor' => 0,
                'refunded_minor' => 0,
            ];
        }

        return $snapshot['attribution'][$key];
    }

    /**
     * @return array<string, int>
     */
    private function emptyTotals(): array
    {
        return [
            'clicks' => 0,
            'products_sold' => 0,
            'attendees_registered' => 0,
            'sales_total_gross_minor' => 0,
            'sales_total_before_additions_minor' => 0,
            'total_tax_minor' => 0,
            'total_fee_minor' => 0,
            'total_refunded_minor' => 0,
            'orders_created' => 0,
            'orders_cancelled' => 0,
        ];
    }

    private static function nonNegativeInt(mixed $value, string $field): int
    {
        if (! is_int($value) && (! is_string($value) || ! ctype_digit($value))) {
            throw new InvalidArgumentException("{$field} must be a non-negative integer.");
        }

        $normalized = (int) $value;
        if ($normalized < 0) {
            throw new InvalidArgumentException("{$field} must be a non-negative integer.");
        }

        return $normalized;
    }

    private static function normalizeTimestamp(mixed $value): string
    {
        if (! is_string($value) && ! $value instanceof DateTimeInterface) {
            throw new InvalidArgumentException('Attribution events require an occurrence timestamp.');
        }

        $date = $value instanceof DateTimeInterface
            ? DateTimeImmutable::createFromInterface($value)
            : new DateTimeImmutable($value, new DateTimeZone('UTC'));

        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    }
}
