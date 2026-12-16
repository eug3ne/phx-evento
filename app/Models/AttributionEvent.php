<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

class AttributionEvent extends Model
{
    public $timestamps = false;

    protected $table = 'attribution_events';

    protected $fillable = [
        'event_key',
        'event_id',
        'event_type',
        'order_id',
        'click_id',
        'occurred_at',
        'event_hash',
        'payload',
        'created_at',
    ];

    protected $casts = [
        'event_id' => 'integer',
        'occurred_at' => 'immutable_datetime',
        'payload' => 'array',
    ];

    protected static function booted(): void
    {
        static::updating(static function (): never {
            throw new LogicException('Attribution events are append-only.');
        });

        static::deleting(static function (): never {
            throw new LogicException('Attribution events are append-only.');
        });
    }
}
