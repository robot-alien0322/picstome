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
        'paid' => 'Paid, not sent to the lab yet',
        'approved' => 'Approved',
        'submitted' => 'Sent to the lab',
        'shipped' => 'Shipped',
        'cancelled' => 'Cancelled',
        'failed' => 'Needs attention',
        'merged' => 'Added to another order',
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
            'cancel_until' => 'datetime',
            'funds_available_at' => 'datetime',
            'held_at' => 'datetime',
            'cancelled_at' => 'datetime',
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

    /** The order this one was added to (an add-on bought during the cancel window). */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(PrintOrder::class, 'parent_id');
    }

    /** Add-ons paid for and folded into this order (their items now belong to this order). */
    public function addons(): HasMany
    {
        return $this->hasMany(PrintOrder::class, 'parent_id');
    }

    /** Paid and still inside the window where the client may add prints or cancel. */
    public function inCancelWindow(): bool
    {
        return $this->status === 'paid' && $this->cancel_until !== null && $this->cancel_until->isFuture();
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
