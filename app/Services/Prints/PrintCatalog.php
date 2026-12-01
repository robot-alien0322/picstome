<?php

namespace App\Services\Prints;

use App\Models\PrintPriceSheet;
use App\Models\PrintProduct;
use App\Models\Team;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The starting product menu, cost refreshes and default price sheets (Eugene fork print store).
 */
class PrintCatalog
{
    /** Starting menu: lustre C-type prints, Hahnemühle Photo Rag, 38 mm canvas (mirror wrap), ChromaLuxe metal. */
    public const DEFAULT_PRODUCTS = [
        ['GLOBAL-PHO-4x6', 'print', 'Photo print', 4, 6, ['finish' => 'lustre']],
        ['GLOBAL-PHO-5x7', 'print', 'Photo print', 5, 7, ['finish' => 'lustre']],
        ['GLOBAL-PHO-8x10', 'print', 'Photo print', 8, 10, ['finish' => 'lustre']],
        ['GLOBAL-PHO-8x12', 'print', 'Photo print', 8, 12, ['finish' => 'lustre']],
        ['GLOBAL-PHO-16x20', 'print', 'Photo print', 16, 20, ['finish' => 'lustre']],
        ['GLOBAL-HPR-8x10', 'fine_art', 'Fine art print (Hahnemühle Photo Rag)', 8, 10, []],
        ['GLOBAL-HPR-11x14', 'fine_art', 'Fine art print (Hahnemühle Photo Rag)', 11, 14, []],
        ['GLOBAL-CAN-11x14', 'canvas', 'Canvas', 11, 14, ['wrap' => 'MirrorWrap']],
        ['GLOBAL-CAN-16x20', 'canvas', 'Canvas', 16, 20, ['wrap' => 'MirrorWrap']],
        ['GLOBAL-CAN-20x30', 'canvas', 'Canvas', 20, 30, ['wrap' => 'MirrorWrap']],
        ['GLOBAL-CAN-24x36', 'canvas', 'Canvas', 24, 36, ['wrap' => 'MirrorWrap']],
        ['GLOBAL-MET-8x10', 'metal', 'Metal print', 8, 10, ['finish' => 'high gloss']],
        ['GLOBAL-MET-16x20', 'metal', 'Metal print', 16, 20, ['finish' => 'high gloss']],
    ];

    public function __construct(protected ProdigiClient $prodigi) {}

    /** Create the starting menu once; never touches products that already exist. */
    public function ensureProducts(): void
    {
        if (PrintProduct::exists()) {
            return;
        }

        foreach (self::DEFAULT_PRODUCTS as $i => [$sku, $category, $name, $w, $h, $attributes]) {
            PrintProduct::create([
                'sku' => $sku, 'category' => $category, 'name' => $name,
                'width_in' => $w, 'height_in' => $h, 'attributes' => $attributes,
                'position' => $i,
            ]);
        }
    }

    /** A team's sheets, creating "Standard" (default) and "Family" the first time. */
    public function ensureSheets(Team $team): void
    {
        if (PrintPriceSheet::where('team_id', $team->id)->exists()) {
            return;
        }

        DB::transaction(function () use ($team) {
            PrintPriceSheet::create(['team_id' => $team->id, 'name' => 'Standard', 'mode' => 'cost_plus',
                'markup_percent' => 100, 'markup_cents' => 0, 'rounding' => 'dollar', 'is_default' => true]);
            PrintPriceSheet::create(['team_id' => $team->id, 'name' => 'Family', 'mode' => 'cost_plus',
                'markup_percent' => 10, 'markup_cents' => 0, 'rounding' => 'dollar', 'is_default' => false]);
        });
    }

    /**
     * Refresh each active product's lab cost and single-item US shipping from Prodigi quotes.
     *
     * @return array{updated: int, failed: array<string, string>}
     */
    public function syncCosts(): array
    {
        $updated = 0;
        $failed = [];

        foreach (PrintProduct::active()->get() as $product) {
            try {
                $item = ['sku' => $product->sku, 'attributes' => $product->attributes ?? []];
                $budget = $this->prodigi->quote([$item], 'Budget');
                $standard = $this->prodigi->quote([$item], 'Standard');

                $product->update([
                    'item_cost_cents' => $budget['items_cents'],
                    'ship_budget_cents' => $budget['shipping_cents'],
                    'ship_standard_cents' => $standard['shipping_cents'],
                    'costs_synced_at' => now(),
                ]);
                $updated++;
            } catch (Throwable $e) {
                $failed[$product->sku] = $e->getMessage();
            }
        }

        return ['updated' => $updated, 'failed' => $failed];
    }
}
