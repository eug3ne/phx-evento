<?php

declare(strict_types=1);

namespace App\Modules\Tracking\Services;

use App\Core\Attribution\AttributionEngine;
use App\Core\Attribution\MoneyMinorUnits;
use App\Models\Affiliate;
use App\Models\AttributionEvent;
use App\Models\EventStatistic;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class AttributionEventLog
{
    public function __construct(
        private readonly AttributionEngine $engine,
    ) {}

    /**
     * Appends an idempotent event and rebuilds the affected event projection.
     *
     * @param  array<string, mixed>  $event
     * @return array{snapshot: array<string, mixed>, inserted: bool, statistic: EventStatistic}
     */
    public function append(array $event): array
    {
        $eventId = (int) ($event['event_id'] ?? 0);
        $eventKey = trim((string) ($event['event_key'] ?? ''));
        if ($eventId <= 0 || $eventKey === '') {
            throw new InvalidArgumentException('Attribution events require a positive event_id and event_key.');
        }

        $payload = self::sortKeys($event);
        $encodedPayload = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $hash = hash('sha256', $encodedPayload);

        return DB::transaction(function () use ($eventId, $eventKey, $payload, $encodedPayload, $hash): array {
            $event = DB::table('items')->where('id', $eventId)->lockForUpdate()->first();
            if (! $event) {
                throw new InvalidArgumentException("Cannot append attribution for unknown event {$eventId}.");
            }

            $inserted = DB::table('attribution_events')->insertOrIgnore([
                'event_key' => $eventKey,
                'event_id' => $eventId,
                'event_type' => (string) ($payload['type'] ?? ''),
                'order_id' => $payload['order_id'] ?? null,
                'click_id' => $payload['click_id'] ?? null,
                'occurred_at' => $payload['occurred_at'] ?? null,
                'event_hash' => $hash,
                'payload' => $encodedPayload,
                'created_at' => now(),
            ]);

            $storedEvent = AttributionEvent::query()->where('event_key', $eventKey)->first();
            if (! $storedEvent || ! hash_equals((string) $storedEvent->event_hash, $hash)) {
                throw new InvalidArgumentException("Event key '{$eventKey}' was already used with a different payload.");
            }

            $events = AttributionEvent::query()
                ->where('event_id', $eventId)
                ->get()
                ->map(static fn (AttributionEvent $item): array => $item->payload)
                ->all();

            $snapshot = $this->engine->replay($eventId, $events);
            if ($inserted > 0) {
                $statistic = $this->persist($eventId, $snapshot);
            } else {
                $statistic = EventStatistic::query()->withTrashed()->where('event_id', $eventId)->firstOrFail();
            }

            return [
                'snapshot' => $snapshot,
                'inserted' => $inserted > 0,
                'statistic' => $statistic,
            ];
        });
    }

    public function rebuild(int $eventId): EventStatistic
    {
        return DB::transaction(function () use ($eventId): EventStatistic {
            $event = DB::table('items')->where('id', $eventId)->lockForUpdate()->first();
            if (! $event) {
                throw new InvalidArgumentException("Cannot rebuild attribution for unknown event {$eventId}.");
            }

            $events = AttributionEvent::query()
                ->where('event_id', $eventId)
                ->get()
                ->map(static fn (AttributionEvent $event): array => $event->payload)
                ->all();

            return $this->persist($eventId, $this->engine->replay($eventId, $events));
        });
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    private function persist(int $eventId, array $snapshot): EventStatistic
    {
        $totals = $snapshot['totals'];
        $now = now();
        $existing = DB::table('event_statistics')->where('event_id', $eventId)->first();
        $statisticData = [
            'products_sold' => $totals['products_sold'],
            'attendees_registered' => $totals['attendees_registered'],
            'sales_total_gross_minor' => $totals['sales_total_gross_minor'],
            'sales_total_before_additions_minor' => $totals['sales_total_before_additions_minor'],
            'total_tax_minor' => $totals['total_tax_minor'],
            'total_fee_minor' => $totals['total_fee_minor'],
            'total_refunded_minor' => $totals['total_refunded_minor'],
            'clicks_count' => $totals['clicks'],
            'sales_total_gross' => MoneyMinorUnits::toDecimal($totals['sales_total_gross_minor']),
            'sales_total_before_additions' => MoneyMinorUnits::toDecimal($totals['sales_total_before_additions_minor']),
            'total_tax' => MoneyMinorUnits::toDecimal($totals['total_tax_minor']),
            'total_fee' => MoneyMinorUnits::toDecimal($totals['total_fee_minor']),
            'total_refunded' => MoneyMinorUnits::toDecimal($totals['total_refunded_minor']),
            'orders_created' => $totals['orders_created'],
            'orders_cancelled' => $totals['orders_cancelled'],
            'version' => (int) ($existing->version ?? 1) + ($existing ? 1 : 0),
            'attribution_snapshot' => json_encode(
                ['currency' => $snapshot['currency'], 'groups' => $snapshot['attribution']],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
            ),
            'updated_at' => $now,
        ];

        if ($existing) {
            $statisticData['deleted_at'] = null;
            DB::table('event_statistics')->where('id', $existing->id)->update($statisticData);
        } else {
            $statisticData['event_id'] = $eventId;
            $statisticData['created_at'] = $now;
            $statisticData['deleted_at'] = null;
            DB::table('event_statistics')->insert($statisticData);
        }

        DB::table('event_daily_statistics')->where('event_id', $eventId)->delete();
        foreach ($snapshot['daily'] as $date => $daily) {
            DB::table('event_daily_statistics')->insert([
                'event_id' => $eventId,
                'date' => $date,
                'products_sold' => $daily['products_sold'],
                'attendees_registered' => $daily['attendees_registered'],
                'sales_total_gross_minor' => $daily['sales_total_gross_minor'],
                'sales_total_before_additions_minor' => $daily['sales_total_before_additions_minor'],
                'total_tax_minor' => $daily['total_tax_minor'],
                'total_fee_minor' => $daily['total_fee_minor'],
                'total_refunded_minor' => $daily['total_refunded_minor'],
                'clicks_count' => $daily['clicks'],
                'sales_total_gross' => MoneyMinorUnits::toDecimal($daily['sales_total_gross_minor']),
                'sales_total_before_additions' => MoneyMinorUnits::toDecimal($daily['sales_total_before_additions_minor']),
                'total_tax' => MoneyMinorUnits::toDecimal($daily['total_tax_minor']),
                'total_fee' => MoneyMinorUnits::toDecimal($daily['total_fee_minor']),
                'total_refunded' => MoneyMinorUnits::toDecimal($daily['total_refunded_minor']),
                'orders_created' => $daily['orders_created'],
                'orders_cancelled' => $daily['orders_cancelled'],
                'version' => 1,
                'created_at' => $now,
                'updated_at' => $now,
                'deleted_at' => null,
            ]);
        }

        Affiliate::query()->where('event_id', $eventId)->update([
            'total_sales' => 0,
            'total_sales_gross' => '0.00',
        ]);
        foreach ($snapshot['affiliates'] as $affiliateId => $affiliate) {
            Affiliate::query()->where('event_id', $eventId)->where('id', $affiliateId)->update([
                'total_sales' => $affiliate['orders_count'],
                'total_sales_gross' => MoneyMinorUnits::toDecimal($affiliate['gross_minor']),
            ]);
        }

        return EventStatistic::query()->withTrashed()->where('event_id', $eventId)->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $value
     * @return array<string, mixed>
     */
    private static function sortKeys(array $value): array
    {
        foreach ($value as &$item) {
            if (is_array($item) && ! array_is_list($item)) {
                $item = self::sortKeys($item);
            }
        }
        unset($item);
        ksort($value);

        return $value;
    }
}
