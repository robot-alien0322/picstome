<?php

namespace App\Services\Prints;

use App\Models\Gallery;
use App\Models\PrintPriceSheet;
use App\Models\PrintPriceSheetItem;
use App\Models\PrintProduct;
use Illuminate\Support\Collection;

/**
 * Client prices for prints (Eugene fork print store).
 *
 * Cost-plus: (lab cost × (1 + markup %) + flat markup) / (1 − Stripe %), then rounded up.
 * Shipping is charged separately at checkout from a Prodigi quote for the whole cart, so it is not
 * baked into item prices (Stripe's fixed 30¢ is added to the shipping line, once per order).
 */
class PrintPricing
{
    public const STRIPE_PERCENT = 2.9;

    public const STRIPE_FIXED_CENTS = 30;

    /** @var array<string, bool> per-request answers for sells() */
    protected static array $sells = [];

    /**
     * Whether a gallery offers prints right now (prints on + something priced on its menu).
     * Memoised per gallery state so a grid of tiles asks the database once.
     */
    public static function sells(Gallery $gallery): bool
    {
        if (! $gallery->prints_enabled || ! \Illuminate\Support\Facades\Route::has('shares.prints.photo')) {
            return false;
        }

        $key = $gallery->id.'|'.$gallery->print_price_sheet_id.'|'.optional($gallery->updated_at)->timestamp;

        return static::$sells[$key] ??= app(static::class)->menu($gallery)->isNotEmpty();
    }

    /** Client price in cents, or null when the product can't be priced yet (no cost, no fixed price). */
    public function price(PrintPriceSheet $sheet, PrintProduct $product, ?PrintPriceSheetItem $item = null): ?int
    {
        if ($item?->price_cents) {
            return $item->price_cents;
        }

        if ($sheet->mode === 'fixed' || $product->item_cost_cents === null) {
            return null;
        }

        $raw = ($product->item_cost_cents * (1 + $sheet->markup_percent / 100) + $sheet->markup_cents)
            / (1 - self::STRIPE_PERCENT / 100);

        return $sheet->rounding === 'cents' ? (int) ceil($raw) : (int) (ceil($raw / 100) * 100);
    }

    /** What's left after the lab and Stripe's percentage, per item (shipping is passed through). */
    public function profit(PrintProduct $product, ?int $priceCents): ?int
    {
        if ($priceCents === null || $product->item_cost_cents === null) {
            return null;
        }

        return (int) floor($priceCents * (1 - self::STRIPE_PERCENT / 100)) - $product->item_cost_cents;
    }

    /** Shipping line for a cart: the Prodigi quote plus Stripe's cut and fixed fee. */
    public function shippingCharge(int $quotedShippingCents): int
    {
        return (int) ceil(($quotedShippingCents + self::STRIPE_FIXED_CENTS) / (1 - self::STRIPE_PERCENT / 100));
    }

    /** The sheet a gallery sells from: its own, else the team default. */
    public function sheetFor(Gallery $gallery): ?PrintPriceSheet
    {
        if ($gallery->print_price_sheet_id) {
            $sheet = PrintPriceSheet::find($gallery->print_price_sheet_id);
            if ($sheet && $sheet->team_id === $gallery->team_id) {
                return $sheet;
            }
        }

        return PrintPriceSheet::where('team_id', $gallery->team_id)->where('is_default', true)->first();
    }

    /**
     * What a gallery offers: enabled, priced products of its sheet.
     *
     * @return Collection<int, array{product: PrintProduct, price_cents: int}>
     */
    public function menu(Gallery $gallery): Collection
    {
        $sheet = $this->sheetFor($gallery);

        if (! $gallery->prints_enabled || ! $sheet) {
            return collect();
        }

        $items = $sheet->items()->get()->keyBy('print_product_id');

        return PrintProduct::active()->get()
            ->filter(fn (PrintProduct $p) => $items->get($p->id)?->enabled ?? true)
            ->map(fn (PrintProduct $p) => ['product' => $p, 'price_cents' => $this->price($sheet, $p, $items->get($p->id))])
            ->filter(fn (array $row) => $row['price_cents'] !== null)
            ->values();
    }
}
