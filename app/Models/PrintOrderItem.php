<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One line of a print order: a photo, a product, copies and the crop (Eugene fork print store). */
class PrintOrderItem extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'attributes' => 'array',
            'crop' => 'array',
            'options' => 'array',
            'copies' => 'integer',
            'unit_price_cents' => 'integer',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(PrintOrder::class, 'print_order_id');
    }

    public function photo(): BelongsTo
    {
        return $this->belongsTo(Photo::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(PrintProduct::class, 'print_product_id');
    }
}
