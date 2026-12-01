<?php

use App\Models\Gallery;
use App\Models\PrintPriceSheet;
use App\Models\PrintPriceSheetItem;
use App\Models\PrintProduct;
use App\Models\User;
use App\Services\Prints\PrintCatalog;
use App\Services\Prints\PrintPricing;
use App\Services\Prints\ProdigiClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['fork.prints.prodigi.env' => 'sandbox', 'fork.prints.prodigi.key' => 'test-key']);
});

function fakeProdigiQuotes(): void
{
    Http::fake([
        'api.sandbox.prodigi.com/*' => function ($request) {
            $method = $request['shippingMethod'];

            return Http::response(['outcome' => 'Created', 'quotes' => [['costSummary' => [
                'items' => ['amount' => '2.00', 'currency' => 'USD'],
                'shipping' => ['amount' => $method === 'Budget' ? '7.04' : '12.44', 'currency' => 'USD'],
                'totalCost' => ['amount' => $method === 'Budget' ? '9.04' : '14.44', 'currency' => 'USD'],
            ]]]]);
        },
    ]);
}

function printProduct(array $attrs = []): PrintProduct
{
    return PrintProduct::create(array_merge([
        'sku' => 'GLOBAL-PHO-8x10', 'category' => 'print', 'name' => 'Photo print',
        'width_in' => 8, 'height_in' => 10, 'attributes' => ['finish' => 'lustre'], 'item_cost_cents' => 200,
    ], $attrs));
}

it('talks to the sandbox with the API key header', function () {
    fakeProdigiQuotes();

    $quote = app(ProdigiClient::class)->quote([['sku' => 'GLOBAL-PHO-8x10', 'attributes' => ['finish' => 'lustre']]], 'Budget');

    expect($quote)->toBe(['items_cents' => 200, 'shipping_cents' => 704, 'total_cents' => 904]);
    Http::assertSent(fn ($r) => str_starts_with($r->url(), 'https://api.sandbox.prodigi.com/v4.0/quotes')
        && $r->hasHeader('X-API-Key', 'test-key') && $r['destinationCountryCode'] === 'US');
});

it('uses the live API only when configured live', function () {
    config(['fork.prints.prodigi.env' => 'live']);
    expect(app(ProdigiClient::class)->env())->toBe('live');

    config(['fork.prints.prodigi.env' => 'anything-else']);
    expect(app(ProdigiClient::class)->env())->toBe('sandbox');
});

it('seeds the starting menu once and syncs costs', function () {
    fakeProdigiQuotes();
    $catalog = app(PrintCatalog::class);

    $catalog->ensureProducts();
    $catalog->ensureProducts();
    expect(PrintProduct::count())->toBe(count(PrintCatalog::DEFAULT_PRODUCTS));

    $result = $catalog->syncCosts();
    $product = PrintProduct::where('sku', 'GLOBAL-PHO-8x10')->first();

    expect($result['updated'])->toBe(count(PrintCatalog::DEFAULT_PRODUCTS))
        ->and($product->item_cost_cents)->toBe(200)
        ->and($product->ship_budget_cents)->toBe(704)
        ->and($product->ship_standard_cents)->toBe(1244)
        ->and($product->costs_synced_at)->not->toBeNull();
});

it('prices cost-plus with Stripe covered, rounded up to the dollar', function () {
    $product = printProduct(['item_cost_cents' => 200]);
    $pricing = app(PrintPricing::class);

    // (2.00 * 2 + 0) / 0.971 = 4.12 -> $5
    $sheet = new PrintPriceSheet(['mode' => 'cost_plus', 'markup_percent' => 100, 'markup_cents' => 0, 'rounding' => 'dollar']);
    expect($pricing->price($sheet, $product))->toBe(500);

    // (2.00 * 1.1 + 1.00) / 0.971 = 3.2956 -> 330 cents
    $sheet = new PrintPriceSheet(['mode' => 'cost_plus', 'markup_percent' => 10, 'markup_cents' => 100, 'rounding' => 'cents']);
    expect($pricing->price($sheet, $product))->toBe(330)
        ->and($pricing->profit($product, 330))->toBeGreaterThanOrEqual(100);
});

it('fixed sheets use the set price and skip unpriced products', function () {
    $product = printProduct();
    $pricing = app(PrintPricing::class);
    $sheet = new PrintPriceSheet(['mode' => 'fixed', 'markup_percent' => 0, 'markup_cents' => 0, 'rounding' => 'dollar']);

    expect($pricing->price($sheet, $product))->toBeNull()
        ->and($pricing->price($sheet, $product, new PrintPriceSheetItem(['price_cents' => 1500])))->toBe(1500);
});

it('charges shipping with Stripe fees covered once per order', function () {
    // (7.04 + 0.30) / 0.971 = 7.559 -> 756
    expect(app(PrintPricing::class)->shippingCharge(704))->toBe(756);
});

it('a gallery sells from its sheet, else the team default, never another team\'s', function () {
    $gallery = Gallery::factory()->create(['prints_enabled' => true]);
    $default = PrintPriceSheet::create(['team_id' => $gallery->team_id, 'name' => 'Standard', 'is_default' => true]);
    $family = PrintPriceSheet::create(['team_id' => $gallery->team_id, 'name' => 'Family']);
    $foreign = PrintPriceSheet::create(['team_id' => Gallery::factory()->create()->team_id, 'name' => 'Other']);
    $pricing = app(PrintPricing::class);

    expect($pricing->sheetFor($gallery)->id)->toBe($default->id);

    $gallery->update(['print_price_sheet_id' => $family->id]);
    expect($pricing->sheetFor($gallery->fresh())->id)->toBe($family->id);

    $gallery->update(['print_price_sheet_id' => $foreign->id]);
    expect($pricing->sheetFor($gallery->fresh())->id)->toBe($default->id);
});

it('the menu only lists enabled, priced products of galleries with prints on', function () {
    $gallery = Gallery::factory()->create(['prints_enabled' => false]);
    $sheet = PrintPriceSheet::create(['team_id' => $gallery->team_id, 'name' => 'Standard', 'is_default' => true]);
    $on = printProduct(['sku' => 'A', 'item_cost_cents' => 200]);
    $off = printProduct(['sku' => 'B', 'item_cost_cents' => 300]);
    $nocost = printProduct(['sku' => 'C', 'item_cost_cents' => null]);
    PrintPriceSheetItem::create(['print_price_sheet_id' => $sheet->id, 'print_product_id' => $off->id, 'enabled' => false]);
    $pricing = app(PrintPricing::class);

    expect($pricing->menu($gallery))->toBeEmpty();

    $gallery->update(['prints_enabled' => true]);
    expect($pricing->menu($gallery->fresh())->pluck('product.sku')->all())->toBe(['A']);
});

it('shows the print store settings page and saves a sheet', function () {
    fakeProdigiQuotes();
    $user = User::factory()->withPersonalTeam()->create();
    actingAs($user);

    get('/settings/prints')->assertOk()->assertSee('Print store')->assertSee('Standard')->assertSee('Family');

    $product = PrintProduct::where('sku', 'GLOBAL-PHO-4x6')->first();
    $sheet = PrintPriceSheet::where('team_id', $user->currentTeam->id)->where('name', 'Family')->first();

    Livewire::test('pages::settings.prints')
        ->call('selectSheet', $sheet->id)
        ->set('markupPercent', 25)
        ->set("enabled.{$product->id}", false)
        ->call('save')
        ->assertHasNoErrors();

    expect($sheet->fresh()->markup_percent)->toBe(25)
        ->and(PrintPriceSheetItem::where('print_price_sheet_id', $sheet->id)->where('print_product_id', $product->id)->value('enabled'))->toBeFalsy();
});

it('cannot open another team\'s sheet', function () {
    $user = User::factory()->withPersonalTeam()->create();
    $other = PrintPriceSheet::create(['team_id' => User::factory()->withPersonalTeam()->create()->currentTeam->id, 'name' => 'Theirs']);
    actingAs($user);

    Livewire::test('pages::settings.prints')
        ->call('selectSheet', $other->id)
        ->assertStatus(404);

    expect($other->fresh()->name)->toBe('Theirs');
});

it("links the print store from the sidebar", function () {
    actingAs(User::factory()->withPersonalTeam()->create());

    get("/galleries")->assertOk()->assertSee(route("settings.prints"), false)->assertSee("Print store");
});
