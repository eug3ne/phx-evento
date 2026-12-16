<?php

declare(strict_types=1);

namespace Tests\Unit\Attribution;

use App\Core\Attribution\AttributionEngine;
use App\Core\Attribution\MoneyMinorUnits;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

class AttributionEngineTest extends TestCase
{
    public function test_late_clicks_refunds_and_duplicate_events_replay_deterministically(): void
    {
        $engine = new AttributionEngine;
        $events = [
            [
                'event_key' => 'order:order-1:event-7',
                'event_id' => 7,
                'type' => 'order',
                'occurred_at' => '2026-03-02T10:00:00Z',
                'order_id' => 'order-1',
                'click_id' => 'click-1',
                'currency' => 'AUD',
                'gross_minor' => 1001,
                'before_additions_minor' => 900,
                'tax_minor' => 51,
                'fee_minor' => 50,
                'products_sold' => 2,
                'attendees_registered' => 2,
            ],
            [
                'event_key' => 'refund:refund-1:event-7',
                'event_id' => 7,
                'type' => 'refund',
                'occurred_at' => '2026-03-04T10:00:00Z',
                'order_id' => 'order-1',
                'currency' => 'AUD',
                'amount_minor' => 333,
            ],
            [
                'event_key' => 'click:click-1:event-7',
                'event_id' => 7,
                'type' => 'click',
                'occurred_at' => '2026-03-01T10:00:00Z',
                'click_id' => 'click-1',
                'attribution' => [
                    'utm_source' => 'newsletter',
                    'utm_medium' => 'email',
                    'utm_campaign' => 'march',
                ],
            ],
        ];

        $incrementalEvents = [];
        $incrementalSnapshots = [];
        foreach ([$events[1], $events[0], $events[2], $events[2]] as $arrivingEvent) {
            $incrementalEvents[] = $arrivingEvent;
            $incrementalSnapshots[] = $engine->canonicalJson($engine->replay(7, $incrementalEvents));
        }

        $fullReplay = $engine->canonicalJson($engine->replay(7, array_reverse($events)));
        $this->assertSame($fullReplay, $incrementalSnapshots[2]);
        $this->assertSame($incrementalSnapshots[2], $incrementalSnapshots[3]);

        $snapshot = $engine->replay(7, $events);
        $this->assertSame(1, $snapshot['totals']['clicks']);
        $this->assertSame(1, $snapshot['totals']['orders_created']);
        $this->assertSame(1001, $snapshot['totals']['sales_total_gross_minor']);
        $this->assertSame(333, $snapshot['totals']['total_refunded_minor']);
        $this->assertSame(1, $snapshot['attribution'][array_key_first($snapshot['attribution'])]['orders_count']);
        $this->assertSame('newsletter', $snapshot['attribution'][array_key_first($snapshot['attribution'])]['utm_source']);
    }

    public function test_decimal_money_conversion_uses_minor_units_without_float_math(): void
    {
        $this->assertSame(1001, MoneyMinorUnits::fromDecimal('10.01'));
        $this->assertSame(-5, MoneyMinorUnits::fromDecimal('-0.05'));
        $this->assertSame('10.01', MoneyMinorUnits::toDecimal(1001));
    }

    public function test_random_event_orderings_have_identical_canonical_replay(): void
    {
        $engine = new AttributionEngine;
        $events = [
            [
                'event_key' => 'order:order-1:event-7',
                'event_id' => 7,
                'type' => 'order',
                'occurred_at' => '2026-03-02T10:00:00Z',
                'order_id' => 'order-1',
                'click_id' => 'click-1',
                'currency' => 'AUD',
                'gross_minor' => 1001,
                'products_sold' => 1,
                'attendees_registered' => 1,
            ],
            [
                'event_key' => 'click:click-1:event-7',
                'event_id' => 7,
                'type' => 'click',
                'occurred_at' => '2026-03-01T10:00:00Z',
                'click_id' => 'click-1',
                'attribution' => ['utm_source' => 'partner'],
            ],
            [
                'event_key' => 'refund:refund-1:event-7',
                'event_id' => 7,
                'type' => 'refund',
                'occurred_at' => '2026-03-04T10:00:00Z',
                'order_id' => 'order-1',
                'currency' => 'AUD',
                'amount_minor' => 1,
            ],
        ];
        $expected = $engine->canonicalJson($engine->replay(7, $events));
        $random = new Randomizer(new Mt19937(20261216));

        for ($index = 0; $index < 100; $index++) {
            $this->assertSame(
                $expected,
                $engine->canonicalJson($engine->replay(7, $random->shuffleArray($events)))
            );
        }
    }

    public function test_over_refunds_and_invalid_decimal_precision_are_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        MoneyMinorUnits::fromDecimal('1.001');
    }

    public function test_refunds_greater_than_original_order_are_rejected(): void
    {
        $engine = new AttributionEngine;
        $events = [
            [
                'event_key' => 'order:order-1:event-7',
                'event_id' => 7,
                'type' => 'order',
                'occurred_at' => '2026-03-02T10:00:00Z',
                'order_id' => 'order-1',
                'currency' => 'AUD',
                'gross_minor' => 100,
            ],
            [
                'event_key' => 'refund:refund-1:event-7',
                'event_id' => 7,
                'type' => 'refund',
                'occurred_at' => '2026-03-04T10:00:00Z',
                'order_id' => 'order-1',
                'currency' => 'AUD',
                'amount_minor' => 101,
            ],
        ];

        $this->expectException(InvalidArgumentException::class);
        $engine->replay(7, $events);
    }

    public function test_conflicting_payloads_for_one_event_key_are_rejected(): void
    {
        $engine = new AttributionEngine;
        $event = [
            'event_key' => 'click:event-1',
            'event_id' => 7,
            'type' => 'click',
            'occurred_at' => '2026-03-01T10:00:00Z',
            'click_id' => 'click-1',
            'attribution' => ['utm_source' => 'one'],
        ];

        $this->expectException(InvalidArgumentException::class);
        $engine->replay(7, [$event, array_replace($event, ['click_id' => 'click-2'])]);
    }
}
