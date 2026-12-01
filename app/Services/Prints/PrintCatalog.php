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
    /**
     * The menu: lustre C-type prints, Hahnemühle Photo Rag, classic frames (plain or matted), 38 mm canvas
     * (mirror wrap) and ChromaLuxe metal. Includes the 3:2 sizes (4x6, 8x12, 12x18, 16x24, 20x30, 24x36)
     * that fit camera photos without cropping. Columns: sku, category, name, width, height, fixed attributes, client options.
     * (Prodigi can't ship 12x18 or 16x24 C-type photo prints to the US; those sizes come as fine art.)
     */
    public const DEFAULT_PRODUCTS = [
        ['GLOBAL-PHO-4x6', 'print', 'Photo print', 4, 6, ['finish' => 'lustre'], []],
        ['GLOBAL-PHO-5x7', 'print', 'Photo print', 5, 7, ['finish' => 'lustre'], []],
        ['GLOBAL-PHO-8x10', 'print', 'Photo print', 8, 10, ['finish' => 'lustre'], []],
        ['GLOBAL-PHO-8x12', 'print', 'Photo print', 8, 12, ['finish' => 'lustre'], []],
        ['GLOBAL-PHO-16x20', 'print', 'Photo print', 16, 20, ['finish' => 'lustre'], []],
        ['GLOBAL-PHO-20x30', 'print', 'Photo print', 20, 30, ['finish' => 'lustre'], []],
        ['GLOBAL-PHO-24x36', 'print', 'Photo print', 24, 36, [], []],
        ['GLOBAL-HPR-8x10', 'fine_art', 'Fine art print (Hahnemühle Photo Rag)', 8, 10, [], []],
        ['GLOBAL-HPR-8x12', 'fine_art', 'Fine art print (Hahnemühle Photo Rag)', 8, 12, [], []],
        ['GLOBAL-HPR-11x14', 'fine_art', 'Fine art print (Hahnemühle Photo Rag)', 11, 14, [], []],
        ['GLOBAL-HPR-12x18', 'fine_art', 'Fine art print (Hahnemühle Photo Rag)', 12, 18, [], []],
        ['GLOBAL-HPR-16x24', 'fine_art', 'Fine art print (Hahnemühle Photo Rag)', 16, 24, [], []],
        ['GLOBAL-HPR-20x30', 'fine_art', 'Fine art print (Hahnemühle Photo Rag)', 20, 30, [], []],
        ['GLOBAL-HPR-24x36', 'fine_art', 'Fine art print (Hahnemühle Photo Rag)', 24, 36, [], []],
        ['GLOBAL-CFP-8x10', 'framed', 'Framed print', 8, 10, [], ['color' => ['black', 'white', 'natural']]],
        ['GLOBAL-CFP-8x12', 'framed', 'Framed print', 8, 12, [], ['color' => ['black', 'white', 'natural']]],
        ['GLOBAL-CFP-11x14', 'framed', 'Framed print', 11, 14, [], ['color' => ['black', 'white', 'natural']]],
        ['GLOBAL-CFP-12x18', 'framed', 'Framed print', 12, 18, [], ['color' => ['black', 'white', 'natural']]],
        ['GLOBAL-CFP-16x20', 'framed', 'Framed print', 16, 20, [], ['color' => ['black', 'white', 'natural']]],
        ['GLOBAL-CFP-16x24', 'framed', 'Framed print', 16, 24, [], ['color' => ['black', 'white', 'natural']]],
        ['GLOBAL-CFP-20x30', 'framed', 'Framed print', 20, 30, [], ['color' => ['black', 'white', 'natural']]],
        ['GLOBAL-CFP-24x36', 'framed', 'Framed print', 24, 36, [], ['color' => ['black', 'white', 'natural']]],
        ['GLOBAL-CFPM-8x10', 'framed_mat', 'Framed print with mat', 8, 10, [], ['color' => ['black', 'white', 'natural']]],
        ['GLOBAL-CFPM-8x12', 'framed_mat', 'Framed print with mat', 8, 12, [], ['color' => ['black', 'white', 'natural']]],
        ['GLOBAL-CFPM-11x14', 'framed_mat', 'Framed print with mat', 11, 14, [], ['color' => ['black', 'white', 'natural']]],
        ['GLOBAL-CFPM-12x18', 'framed_mat', 'Framed print with mat', 12, 18, [], ['color' => ['black', 'white', 'natural']]],
        ['GLOBAL-CFPM-16x20', 'framed_mat', 'Framed print with mat', 16, 20, [], ['color' => ['black', 'white', 'natural']]],
        ['GLOBAL-CFPM-16x24', 'framed_mat', 'Framed print with mat', 16, 24, [], ['color' => ['black', 'white', 'natural']]],
        ['GLOBAL-CFPM-20x30', 'framed_mat', 'Framed print with mat', 20, 30, [], ['color' => ['black', 'white', 'natural']]],
        ['GLOBAL-CFPM-24x36', 'framed_mat', 'Framed print with mat', 24, 36, [], ['color' => ['black', 'white', 'natural']]],
        ['GLOBAL-CAN-8x12', 'canvas', 'Canvas', 8, 12, ['wrap' => 'MirrorWrap'], []],
        ['GLOBAL-CAN-11x14', 'canvas', 'Canvas', 11, 14, ['wrap' => 'MirrorWrap'], []],
        ['GLOBAL-CAN-12x18', 'canvas', 'Canvas', 12, 18, ['wrap' => 'MirrorWrap'], []],
        ['GLOBAL-CAN-16x20', 'canvas', 'Canvas', 16, 20, ['wrap' => 'MirrorWrap'], []],
        ['GLOBAL-CAN-16x24', 'canvas', 'Canvas', 16, 24, ['wrap' => 'MirrorWrap'], []],
        ['GLOBAL-CAN-20x30', 'canvas', 'Canvas', 20, 30, ['wrap' => 'MirrorWrap'], []],
        ['GLOBAL-CAN-24x36', 'canvas', 'Canvas', 24, 36, ['wrap' => 'MirrorWrap'], []],
        ['GLOBAL-MET-8x10', 'metal', 'Metal print', 8, 10, ['finish' => 'high gloss'], []],
        ['GLOBAL-MET-8x12', 'metal', 'Metal print', 8, 12, ['finish' => 'high gloss'], []],
        ['GLOBAL-MET-12x18', 'metal', 'Metal print', 12, 18, ['finish' => 'high gloss'], []],
        ['GLOBAL-MET-16x20', 'metal', 'Metal print', 16, 20, ['finish' => 'high gloss'], []],
        ['GLOBAL-MET-16x24', 'metal', 'Metal print', 16, 24, ['finish' => 'high gloss'], []],
        ['GLOBAL-MET-20x30', 'metal', 'Metal print', 20, 30, ['finish' => 'high gloss'], []],
        ['GLOBAL-MET-24x36', 'metal', 'Metal print', 24, 36, ['finish' => 'high gloss'], []],
    ];

    public function __construct(protected ProdigiClient $prodigi) {}

    /**
     * Add any menu products that don't exist yet (by SKU) and keep the menu order. Never changes a
     * product's other settings, so anything turned off or edited stays that way.
     */
    public function ensureProducts(): void
    {
        $existing = PrintProduct::pluck('id', 'sku');

        foreach (self::DEFAULT_PRODUCTS as $i => [$sku, $category, $name, $w, $h, $attributes, $options]) {
            if ($existing->has($sku)) {
                PrintProduct::whereKey($existing[$sku])->update(['position' => $i]);

                continue;
            }

            PrintProduct::create([
                'sku' => $sku, 'category' => $category, 'name' => $name,
                'width_in' => $w, 'height_in' => $h, 'attributes' => $attributes,
                'options' => $options ?: null, 'position' => $i,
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
                $item = ['sku' => $product->sku, 'attributes' => $product->labAttributes()];

                // Matted frames print a smaller window than the frame: keep Prodigi's print area for the crop.
                if ($product->category === 'framed_mat') {
                    try {
                        $area = $this->prodigi->product($product->sku)['variants'][0]['printAreaSizes']['default'] ?? null;
                        if (! empty($area['horizontalResolution']) && ! empty($area['verticalResolution'])) {
                            $product->print_area = ['w' => (int) $area['horizontalResolution'], 'h' => (int) $area['verticalResolution']];
                        }
                    } catch (Throwable) {
                        // keep the last known print area; the price still updates
                    }
                }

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
