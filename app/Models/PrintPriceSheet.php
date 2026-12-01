<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * What clients pay for prints in a gallery (Eugene fork print store).
 * cost_plus: price follows the lab cost (markup %, + flat, + Stripe's cut), refreshed with the costs.
 * fixed: a price per product, set by hand.
 */
class PrintPriceSheet extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
            'markup_percent' => 'integer',
            'markup_cents' => 'integer',
        ];
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(PrintPriceSheetItem::class);
    }

    public function galleries(): HasMany
    {
        return $this->hasMany(Gallery::class);
    }
}
