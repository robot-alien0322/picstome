<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/** A client's print order: one Stripe checkout, later one Prodigi order (Eugene fork print store). */
class PrintOrder extends Model
{
    protected $guarded = [];

    public const STATUS_LABELS = [
        'pending_payment' => 'Waiting for payment',
        'paid' => 'Paid, waiting for approval',
        'approved' => 'Approved',
        'submitted' => 'Sent to the lab',
        'shipped' => 'Shipped',
        'cancelled' => 'Cancelled',
        'failed' => 'Needs attention',
    ];

    protected static function booted(): void
    {
        static::creating(function (PrintOrder $order) {
            $order->ulid ??= (string) Str::ulid();
        });
    }

    protected function casts(): array
    {
        return [
            'shipping_address' => 'array',
            'tracking' => 'array',
            'paid_at' => 'datetime',
            'approved_at' => 'datetime',
            'submitted_at' => 'datetime',
            'shipped_at' => 'datetime',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'ulid';
    }

    public function items(): HasMany
    {
        return $this->hasMany(PrintOrderItem::class);
    }

    public function gallery(): BelongsTo
    {
        return $this->belongsTo(Gallery::class);
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function statusLabel(): string
    {
        return self::STATUS_LABELS[$this->status] ?? $this->status;
    }

    public function number(): string
    {
        return 'P-'.str_pad((string) $this->id, 5, '0', STR_PAD_LEFT);
    }
}
