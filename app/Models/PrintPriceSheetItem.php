<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One product on a price sheet: offered or not, and its fixed price / override (Eugene fork). */
class PrintPriceSheetItem extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'price_cents' => 'integer',
        ];
    }

    public function sheet(): BelongsTo
    {
        return $this->belongsTo(PrintPriceSheet::class, 'print_price_sheet_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(PrintProduct::class, 'print_product_id');
    }
}
