<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attribution_events', function (Blueprint $table): void {
            $table->id();
            $table->string('event_key', 190)->unique();
            $table->foreignId('event_id')->constrained('items')->restrictOnDelete();
            $table->string('event_type', 30);
            $table->string('order_id', 100)->nullable()->index();
            $table->string('click_id', 255)->nullable()->index();
            $table->timestamp('occurred_at', 6)->index();
            $table->char('event_hash', 64);
            $table->jsonb('payload');
            $table->timestamp('created_at', 0);
            $table->index(['event_id', 'occurred_at', 'event_key'], 'attribution_events_replay_idx');
        });

        Schema::table('event_statistics', function (Blueprint $table): void {
            $table->integer('clicks_count')->default(0);
            $table->bigInteger('sales_total_gross_minor')->default(0);
            $table->bigInteger('sales_total_before_additions_minor')->default(0);
            $table->bigInteger('total_tax_minor')->default(0);
            $table->bigInteger('total_fee_minor')->default(0);
            $table->bigInteger('total_refunded_minor')->default(0);
            $table->jsonb('attribution_snapshot')->nullable();
        });

        Schema::table('event_daily_statistics', function (Blueprint $table): void {
            $table->integer('clicks_count')->default(0);
            $table->bigInteger('sales_total_gross_minor')->default(0);
            $table->bigInteger('sales_total_before_additions_minor')->default(0);
            $table->bigInteger('total_tax_minor')->default(0);
            $table->bigInteger('total_fee_minor')->default(0);
            $table->bigInteger('total_refunded_minor')->default(0);
        });

        foreach (DB::table('event_statistics')->get() as $stat) {
            DB::table('event_statistics')->where('id', $stat->id)->update([
                'sales_total_gross_minor' => self::toMinor((string) $stat->sales_total_gross),
                'sales_total_before_additions_minor' => self::toMinor((string) $stat->sales_total_before_additions),
                'total_tax_minor' => self::toMinor((string) $stat->total_tax),
                'total_fee_minor' => self::toMinor((string) $stat->total_fee),
                'total_refunded_minor' => self::toMinor((string) $stat->total_refunded),
            ]);
        }

        foreach (DB::table('event_daily_statistics')->get() as $stat) {
            DB::table('event_daily_statistics')->where('id', $stat->id)->update([
                'sales_total_gross_minor' => self::toMinor((string) $stat->sales_total_gross),
                'sales_total_before_additions_minor' => self::toMinor((string) $stat->sales_total_before_additions),
                'total_tax_minor' => self::toMinor((string) $stat->total_tax),
                'total_fee_minor' => self::toMinor((string) $stat->total_fee),
                'total_refunded_minor' => self::toMinor((string) $stat->total_refunded),
            ]);
        }

        self::backfillOrders();
    }

    public function down(): void
    {
        Schema::table('event_daily_statistics', function (Blueprint $table): void {
            $table->dropColumn([
                'clicks_count',
                'sales_total_gross_minor',
                'sales_total_before_additions_minor',
                'total_tax_minor',
                'total_fee_minor',
                'total_refunded_minor',
            ]);
        });

        Schema::table('event_statistics', function (Blueprint $table): void {
            $table->dropColumn([
                'clicks_count',
                'sales_total_gross_minor',
                'sales_total_before_additions_minor',
                'total_tax_minor',
                'total_fee_minor',
                'total_refunded_minor',
                'attribution_snapshot',
            ]);
        });

        Schema::dropIfExists('attribution_events');
    }

    private static function backfillOrders(): void
    {
        $orders = DB::table('orders')
            ->join('item_order', 'item_order.order_id', '=', 'orders.id')
            ->join('items', 'items.id', '=', 'item_order.item_id')
            ->leftJoin('users', 'users.id', '=', 'items.user_id')
            ->select([
                'orders.*',
                'item_order.item_id as event_id',
                'users.currency as event_currency',
            ])
            ->orderBy('orders.id')
            ->orderBy('item_order.item_id')
            ->get();

        foreach ($orders as $order) {
            $orderId = (string) ($order->uuid ?: 'order-'.$order->id);
            $occurredAt = self::normalizeTimestamp((string) ($order->created_at ?: '1970-01-01 00:00:00'));
            $attendeeTotals = DB::table('attendees')
                ->where('order_id', $order->id)
                ->where('item_id', $order->event_id)
                ->selectRaw('COUNT(*) as attendee_count, COALESCE(SUM(quantity), 0) as product_count')
                ->first();

            $attribution = [
                'utm_source' => $order->utm_source,
                'utm_medium' => $order->utm_medium,
                'utm_campaign' => $order->utm_campaign,
                'utm_term' => $order->utm_term,
                'utm_content' => $order->utm_content,
                'affiliate_id' => $order->affiliate_id ? (int) $order->affiliate_id : null,
            ];
            $clickId = $order->gclid ?: $order->fbclid;
            $payload = [
                'event_key' => "order:{$orderId}:{$order->event_id}",
                'event_id' => (int) $order->event_id,
                'type' => 'order',
                'occurred_at' => $occurredAt,
                'order_id' => $orderId,
                'click_id' => $clickId,
                'currency' => strtoupper((string) ($order->event_currency ?: env('DEFAULT_CURRENCY', 'AUD'))),
                'gross_minor' => self::toMinor((string) $order->total_gross),
                'before_additions_minor' => self::toMinor((string) $order->total_before_additions),
                'tax_minor' => self::toMinor((string) $order->total_tax),
                'fee_minor' => self::toMinor((string) $order->total_fee),
                'products_sold' => max(1, (int) ($attendeeTotals->product_count ?? 0)),
                'attendees_registered' => (int) ($attendeeTotals->attendee_count ?? 0),
                'affiliate_id' => $attribution['affiliate_id'],
                'attribution' => $attribution,
            ];
            self::insertEvent($payload);

            $refundedMinor = self::toMinor((string) $order->total_refunded);
            if ($refundedMinor > 0) {
                $refundAt = self::normalizeTimestamp((string) ($order->updated_at ?: $occurredAt));
                self::insertEvent([
                    'event_key' => "refund:legacy:{$orderId}:{$order->event_id}",
                    'event_id' => (int) $order->event_id,
                    'type' => 'refund',
                    'occurred_at' => $refundAt,
                    'order_id' => $orderId,
                    'currency' => strtoupper((string) ($order->event_currency ?: env('DEFAULT_CURRENCY', 'AUD'))),
                    'amount_minor' => $refundedMinor,
                ]);
            }

            if ($order->statistics_decremented_at !== null) {
                self::insertEvent([
                    'event_key' => "cancel:legacy:{$orderId}:{$order->event_id}",
                    'event_id' => (int) $order->event_id,
                    'type' => 'cancel',
                    'occurred_at' => self::normalizeTimestamp((string) $order->statistics_decremented_at),
                    'order_id' => $orderId,
                ]);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private static function insertEvent(array $payload): void
    {
        $payload = self::sortKeys($payload);
        $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        DB::table('attribution_events')->insertOrIgnore([
            'event_key' => $payload['event_key'],
            'event_id' => $payload['event_id'],
            'event_type' => $payload['type'],
            'order_id' => $payload['order_id'] ?? null,
            'click_id' => $payload['click_id'] ?? null,
            'occurred_at' => $payload['occurred_at'],
            'event_hash' => hash('sha256', $json),
            'payload' => $json,
            'created_at' => now(),
        ]);
    }

    private static function toMinor(string $decimal): int
    {
        if (! preg_match('/^(-?)(\d+)(?:\.(\d{1,2}))?$/', trim($decimal), $matches)) {
            throw new InvalidArgumentException("Invalid legacy decimal amount '{$decimal}'.");
        }

        $minor = ((int) $matches[2] * 100) + (int) str_pad($matches[3] ?? '', 2, '0');

        return ($matches[1] ?? '') === '-' ? -$minor : $minor;
    }

    private static function normalizeTimestamp(string $timestamp): string
    {
        return (new DateTimeImmutable($timestamp, new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone('UTC'))
            ->format('Y-m-d\TH:i:sP');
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
};
