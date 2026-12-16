<?php

declare(strict_types=1);

namespace App\Modules\Tracking\Http\Actions;

use App\Core\Attribution\MoneyMinorUnits;
use App\Core\JsonApi\JsonApiSerializer;
use App\Models\Attendee;
use App\Models\CheckInList;
use App\Models\EventDailyStatistic;
use App\Models\EventStatistic;
use App\Models\Item;
use App\Models\WaitlistEntry;
use App\Modules\Tracking\Services\AttributionEventLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class EventStatsAction
{
    public function __construct(
        private readonly JsonApiSerializer $serializer,
        private readonly AttributionEventLog $eventLog,
    ) {}

    public function eventStats(int $eventId, Request $request): JsonResponse
    {
        $stat = EventStatistic::firstOrCreate(
            ['event_id' => $eventId],
            [
                'products_sold' => 0,
                'attendees_registered' => 0,
                'sales_total_gross' => 0.00,
                'sales_total_before_additions' => 0.00,
                'total_tax' => 0.00,
                'total_fee' => 0.00,
                'total_refunded' => 0.00,
                'orders_created' => 0,
                'orders_cancelled' => 0,
                'version' => 1,
                'clicks_count' => 0,
                'sales_total_gross_minor' => 0,
                'sales_total_before_additions_minor' => 0,
                'total_tax_minor' => 0,
                'total_fee_minor' => 0,
                'total_refunded_minor' => 0,
            ]
        );
        if ($stat->attribution_snapshot === null) {
            $stat = $this->eventLog->rebuild($eventId);
        }

        $dailyQuery = EventDailyStatistic::where('event_id', $eventId)->orderBy('date');
        if ($request->filled('start_date') && $request->filled('end_date')) {
            $dailyQuery->whereBetween('date', [$request->query('start_date'), $request->query('end_date')]);
        }
        $dailyStats = $dailyQuery->get();

        $utmStats = array_values(array_filter(array_map(
            static fn (array $group): array => [
                'utm_source' => $group['utm_source'],
                'utm_medium' => $group['utm_medium'],
                'utm_campaign' => $group['utm_campaign'],
                'orders_count' => $group['orders_count'],
                'clicks' => $group['clicks'],
                'total_gross' => (float) MoneyMinorUnits::toDecimal($group['gross_minor']),
                'gross_minor' => $group['gross_minor'],
                'refunded_minor' => $group['refunded_minor'],
            ],
            $stat->attribution_snapshot['groups'] ?? []
        ), static fn (array $group): bool => $group['utm_source'] !== null));

        return response()->json([
            'data' => [
                'event_id' => $eventId,
                'currency' => $stat->attribution_snapshot['currency'] ?? strtoupper((string) config('evento.default_currency', 'AUD')),
                'products_sold' => (int) $stat->products_sold,
                'attendees_registered' => (int) $stat->attendees_registered,
                'sales_total_gross_minor' => (int) $stat->sales_total_gross_minor,
                'sales_total_before_additions_minor' => (int) $stat->sales_total_before_additions_minor,
                'total_tax_minor' => (int) $stat->total_tax_minor,
                'total_fee_minor' => (int) $stat->total_fee_minor,
                'total_refunded_minor' => (int) $stat->total_refunded_minor,
                'sales_total_gross' => (float) MoneyMinorUnits::toDecimal((int) $stat->sales_total_gross_minor),
                'sales_total_before_additions' => (float) MoneyMinorUnits::toDecimal((int) $stat->sales_total_before_additions_minor),
                'total_tax' => (float) MoneyMinorUnits::toDecimal((int) $stat->total_tax_minor),
                'total_fee' => (float) MoneyMinorUnits::toDecimal((int) $stat->total_fee_minor),
                'total_refunded' => (float) MoneyMinorUnits::toDecimal((int) $stat->total_refunded_minor),
                'orders_created' => (int) $stat->orders_created,
                'orders_cancelled' => (int) $stat->orders_cancelled,
                'version' => (int) $stat->version,
                'clicks' => (int) $stat->clicks_count,
                'daily_stats' => $dailyStats,
                'utm_attribution' => $utmStats,
            ],
        ]);
    }

    public function organizerStats(int $organizerId): JsonResponse
    {
        $eventIds = Item::where('user_id', $organizerId)->pluck('id');
        $stats = EventStatistic::whereIn('event_id', $eventIds)->get();
        foreach ($stats as $index => $stat) {
            if ($stat->attribution_snapshot === null) {
                $stats[$index] = $this->eventLog->rebuild((int) $stat->event_id);
            }
        }
        $currencyTotals = [];

        foreach ($stats as $stat) {
            $currency = $stat->attribution_snapshot['currency'] ?? strtoupper((string) config('evento.default_currency', 'AUD'));
            $currencyTotals[$currency] ??= [
                'currency' => $currency,
                'sales_total_gross_minor' => 0,
                'sales_total_before_additions_minor' => 0,
                'total_tax_minor' => 0,
                'total_fee_minor' => 0,
                'total_refunded_minor' => 0,
            ];

            foreach ([
                'sales_total_gross_minor',
                'sales_total_before_additions_minor',
                'total_tax_minor',
                'total_fee_minor',
                'total_refunded_minor',
            ] as $field) {
                $currencyTotals[$currency][$field] += (int) $stat->{$field};
            }
        }

        ksort($currencyTotals);
        $currencyTotals = array_values($currencyTotals);
        $singleCurrencyTotals = count($currencyTotals) === 1 ? $currencyTotals[0] : null;

        return response()->json([
            'data' => [
                'organizer_id' => $organizerId,
                'total_events' => $eventIds->count(),
                'products_sold' => (int) $stats->sum('products_sold'),
                'attendees_registered' => (int) $stats->sum('attendees_registered'),
                'sales_total_gross' => $singleCurrencyTotals ? (float) MoneyMinorUnits::toDecimal($singleCurrencyTotals['sales_total_gross_minor']) : ($currencyTotals === [] ? 0.0 : null),
                'sales_total_before_additions' => $singleCurrencyTotals ? (float) MoneyMinorUnits::toDecimal($singleCurrencyTotals['sales_total_before_additions_minor']) : ($currencyTotals === [] ? 0.0 : null),
                'total_tax' => $singleCurrencyTotals ? (float) MoneyMinorUnits::toDecimal($singleCurrencyTotals['total_tax_minor']) : ($currencyTotals === [] ? 0.0 : null),
                'total_fee' => $singleCurrencyTotals ? (float) MoneyMinorUnits::toDecimal($singleCurrencyTotals['total_fee_minor']) : ($currencyTotals === [] ? 0.0 : null),
                'total_refunded' => $singleCurrencyTotals ? (float) MoneyMinorUnits::toDecimal($singleCurrencyTotals['total_refunded_minor']) : ($currencyTotals === [] ? 0.0 : null),
                'currency_totals' => $currencyTotals,
                'orders_created' => (int) $stats->sum('orders_created'),
                'orders_cancelled' => (int) $stats->sum('orders_cancelled'),
            ],
        ]);
    }

    public function waitlistStats(int $eventId): JsonResponse
    {
        $entries = WaitlistEntry::where('event_id', $eventId)->get();

        return response()->json([
            'data' => [
                'event_id' => $eventId,
                'total_entries' => $entries->count(),
                'total_quantity' => (int) $entries->sum('quantity'),
                'waiting' => $entries->where('status', 'WAITING')->count(),
                'notified' => $entries->where('status', 'NOTIFIED')->count(),
                'converted' => $entries->where('status', 'CONVERTED')->count(),
                'expired' => $entries->where('status', 'EXPIRED')->count(),
            ],
        ]);
    }

    public function checkInListStats(string $shortId): JsonResponse
    {
        $list = CheckInList::where('short_id', $shortId)->first();
        if (! $list) {
            return $this->serializer->errorResponse('Not Found', "Check-in list '{$shortId}' not found.", 404);
        }

        $attendees = Attendee::where('item_id', $list->event_id)->get();
        $totalAttendees = $attendees->count();
        $checkedInAttendees = $attendees->where('check_in', true)->count();
        $totalTickets = (int) $attendees->sum('quantity');
        $checkedInTickets = (int) $attendees->sum('checked_in_qty');

        return response()->json([
            'data' => [
                'short_id' => $list->short_id,
                'name' => $list->name,
                'event_id' => $list->event_id,
                'total_attendees' => $totalAttendees,
                'checked_in_attendees' => $checkedInAttendees,
                'total_tickets' => $totalTickets,
                'checked_in_tickets' => $checkedInTickets,
                'percentage_checked_in' => $totalTickets > 0 ? round(($checkedInTickets / $totalTickets) * 100, 2) : 0.0,
            ],
        ]);
    }
}
