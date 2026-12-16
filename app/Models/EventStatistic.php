<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class EventStatistic extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'event_statistics';

    protected $fillable = [
        'event_id',
        'products_sold',
        'attendees_registered',
        'sales_total_gross',
        'sales_total_before_additions',
        'total_tax',
        'total_fee',
        'total_refunded',
        'orders_created',
        'orders_cancelled',
        'version',
        'clicks_count',
        'sales_total_gross_minor',
        'sales_total_before_additions_minor',
        'total_tax_minor',
        'total_fee_minor',
        'total_refunded_minor',
        'attribution_snapshot',
    ];

    protected $casts = [
        'event_id' => 'integer',
        'products_sold' => 'integer',
        'attendees_registered' => 'integer',
        'sales_total_gross' => 'float',
        'sales_total_before_additions' => 'float',
        'total_tax' => 'float',
        'total_fee' => 'float',
        'total_refunded' => 'float',
        'orders_created' => 'integer',
        'orders_cancelled' => 'integer',
        'version' => 'integer',
        'clicks_count' => 'integer',
        'sales_total_gross_minor' => 'integer',
        'sales_total_before_additions_minor' => 'integer',
        'total_tax_minor' => 'integer',
        'total_fee_minor' => 'integer',
        'total_refunded_minor' => 'integer',
        'attribution_snapshot' => 'array',
    ];

    public function event(): BelongsTo
    {
        return $this->belongsTo(Item::class, 'event_id');
    }
}
