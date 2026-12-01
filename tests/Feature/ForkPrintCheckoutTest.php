<?php

use App\Models\Gallery;
use App\Models\Photo;
use App\Models\PrintOrder;
use App\Models\PrintPriceSheet;
use App\Models\PrintProduct;
use App\Models\User;
use App\Notifications\PrintOrderPaid;
use App\Services\Prints\PrintCart;
use App\Services\Prints\PrintCheckout;
use App\Services\Prints\PrintCrop;
use App\Services\Prints\StripeCheckoutGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

use function Pest\Laravel\get;

uses(RefreshDatabase::class);

class FakeStripeGateway extends StripeCheckoutGateway
{
    public array $created = [];

    public array $sessions = [];

    public function createSession(array $params): array
    {
        $this->created[] = $params;
        $id = 'cs_test_'.count($this->created);
        $this->sessions[$id] = ['id' => $id, 'payment_status' => 'unpaid', 'amount_total' => 0];

        return ['id' => $id, 'url' => 'https://checkout.stripe.test/'.$id];
    }

    public function retrieveSession(string $id): array
    {
        return $this->sessions[$id] ?? throw new RuntimeException('no such session');
    }
}

beforeEach(function () {
    config(['fork.prints.prodigi.env' => 'sandbox', 'fork.prints.prodigi.key' => 'test-key', 'fork.prints.shipping_method' => 'Budget', 'fork.prints.stripe_tax' => false]);
    Http::fake(['api.sandbox.prodigi.com/*' => Http::response(['outcome' => 'Created', 'quotes' => [['costSummary' => [
        'items' => ['amount' => '2.00'], 'shipping' => ['amount' => '7.04'], 'totalCost' => ['amount' => '9.04'],
    ]]]])]);
    $this->stripe = new FakeStripeGateway;
    app()->instance(StripeCheckoutGateway::class, $this->stripe);

    $this->gallery = Gallery::factory()->create(['is_shared' => true, 'prints_enabled' => true]);
    PrintPriceSheet::create(['team_id' => $this->gallery->team_id, 'name' => 'Standard', 'is_default' => true,
        'mode' => 'cost_plus', 'markup_percent' => 100, 'markup_cents' => 0, 'rounding' => 'dollar']);
    $this->product = PrintProduct::create(['sku' => 'GLOBAL-PHO-8x10', 'category' => 'print', 'name' => 'Photo print',
        'width_in' => 8, 'height_in' => 10, 'attributes' => ['finish' => 'lustre'], 'item_cost_cents' => 200]);
    $this->photo = Photo::factory()->for($this->gallery)->create(['name' => 'DSC0001.jpg', 'width' => 6000, 'height' => 4000, 'status' => 'processed']);
});

it('frames a landscape photo with a landscape print, centered', function () {
    // 8x10 turned landscape = 1.25; photo 1.5 -> full height, 0.8333 width
    $crop = PrintCrop::make($this->photo, $this->product);

    expect($crop['h'])->toBe(1.0)
        ->and(round($crop['w'], 4))->toBe(0.8333)
        ->and(round($crop['x'], 4))->toBe(0.0833)
        ->and($crop['y'])->toBe(0.0)
        ->and(PrintCrop::quality($this->photo, $this->product))->toBe('good');

    // positions are clamped inside the photo
    expect(PrintCrop::make($this->photo, $this->product, 5, -3))->toMatchArray(['x' => round(1 - $crop['w'], 6), 'y' => 0.0]);
});

it('flags photos too small for a big print', function () {
    $small = Photo::factory()->for($this->gallery)->create(['width' => 1200, 'height' => 800]);
    $big = PrintProduct::create(['sku' => 'BIG', 'category' => 'canvas', 'name' => 'Canvas', 'width_in' => 24, 'height_in' => 36, 'item_cost_cents' => 6000]);

    expect(PrintCrop::ppi($small, $big))->toBeLessThan(100)
        ->and(PrintCrop::quality($small, $big))->toBe('low')
        ->and(PrintCrop::quality($this->photo, $big))->toBe('good');
});

it('cart prices come from the sheet, and drop products taken off the menu', function () {
    $cart = app(PrintCart::class);
    $cart->add($this->gallery, $this->photo, $this->product, 3, PrintCrop::make($this->photo, $this->product));

    $lines = $cart->lines($this->gallery);
    expect($lines)->toHaveCount(1)
        ->and($lines[0]['unit_cents'])->toBe(500)
        ->and($lines[0]['total_cents'])->toBe(1500)
        ->and($cart->count($this->gallery))->toBe(3);

    $this->product->update(['active' => false]);
    expect($cart->lines($this->gallery))->toBeEmpty();
});

it('checkout creates the order and a Stripe session with prints and shipping', function () {
    app(PrintCart::class)->add($this->gallery, $this->photo, $this->product, 2, PrintCrop::make($this->photo, $this->product));

    $url = app(PrintCheckout::class)->start($this->gallery);
    $order = PrintOrder::first();
    $params = $this->stripe->created[0];

    expect($url)->toBe('https://checkout.stripe.test/cs_test_1')
        ->and($order->status)->toBe('pending_payment')
        ->and($order->items_cents)->toBe(1000)
        ->and($order->shipping_cents)->toBe(756) // (7.04 + 0.30) / 0.971
        ->and($order->total_cents)->toBe(1756)
        ->and($order->lab_cost_cents)->toBe(904)
        ->and($order->stripe_session_id)->toBe('cs_test_1')
        ->and($order->items)->toHaveCount(1)
        ->and($order->items[0]->copies)->toBe(2)
        ->and($order->items[0]->crop)->toHaveKeys(['x', 'y', 'w', 'h'])
        ->and($params['line_items'])->toHaveCount(1)
        ->and($params['line_items'][0]['price_data']['unit_amount'])->toBe(500)
        ->and($params['line_items'][0]['price_data']['tax_behavior'])->toBe('exclusive')
        ->and($params['shipping_options'][0]['shipping_rate_data']['fixed_amount']['amount'])->toBe(756)
        ->and($params)->not->toHaveKey('automatic_tax')
        ->and($params['shipping_address_collection']['allowed_countries'])->toBe(['US'])
        ->and($params['client_reference_id'])->toBe($order->ulid);
});

it('return page marks the order paid only when Stripe says it was paid in full', function () {
    Notification::fake();
    app(PrintCart::class)->add($this->gallery, $this->photo, $this->product, 1, PrintCrop::make($this->photo, $this->product));
    app(PrintCheckout::class)->start($this->gallery);
    $order = PrintOrder::first();

    // not paid yet
    get(route('shares.prints.order', ['gallery' => $this->gallery, 'order' => $order]).'?session_id=cs_test_1')
        ->assertOk()->assertSee('Order not paid yet');
    expect($order->fresh()->status)->toBe('pending_payment');

    // paid, but for the wrong amount
    $this->stripe->sessions['cs_test_1'] = ['id' => 'cs_test_1', 'payment_status' => 'paid', 'amount_total' => 100];
    expect(app(PrintCheckout::class)->confirm($order->fresh(), 'cs_test_1'))->toBeFalse();

    // someone else's session id
    expect(app(PrintCheckout::class)->confirm($order->fresh(), 'cs_test_999'))->toBeFalse();

    $this->stripe->sessions['cs_test_1'] = [
        'id' => 'cs_test_1', 'payment_status' => 'paid', 'amount_total' => $order->total_cents, 'payment_intent' => 'pi_123',
        'customer_details' => ['email' => 'client@example.com', 'name' => 'Card Name', 'phone' => '+15045550100'],
        'collected_information' => ['shipping_details' => ['name' => 'Jane Client', 'address' => ['line1' => '1 Main St', 'city' => 'New Orleans', 'state' => 'LA', 'postal_code' => '70116', 'country' => 'US']]],
    ];

    get(route('shares.prints.order', ['gallery' => $this->gallery, 'order' => $order]).'?session_id=cs_test_1')
        ->assertOk()->assertSee('Thank you!');

    $order->refresh();
    expect($order->status)->toBe('paid')
        ->and($order->customer_email)->toBe('client@example.com')
        ->and($order->customer_name)->toBe('Jane Client')
        ->and($order->shipping_address['city'])->toBe('New Orleans')
        ->and($order->stripe_payment_intent)->toBe('pi_123')
        ->and(app(PrintCart::class)->count($this->gallery))->toBe(0);

    Notification::assertSentTo($this->gallery->team->owner, PrintOrderPaid::class);

    // a second confirm is harmless
    expect(app(PrintCheckout::class)->confirm($order, 'cs_test_1'))->toBeTrue();
    Notification::assertSentTimes(PrintOrderPaid::class, 1);
});

it('refuses a live Stripe key while Prodigi is in sandbox', function () {
    app()->forgetInstance(StripeCheckoutGateway::class);
    config(['fork.prints.stripe_secret' => 'sk_live_abc']);

    app(StripeCheckoutGateway::class)->createSession([]);
})->throws(RuntimeException::class, 'Refusing a live Stripe key');

it('print pages need a shared gallery with prints on and the photo in it', function () {
    $other = Photo::factory()->create(['width' => 6000, 'height' => 4000]);

    get(route('shares.prints.photo', ['gallery' => $this->gallery, 'photo' => $this->photo]))->assertOk()->assertSee('Select a product')->assertSee('Photo prints');
    get(route('shares.prints.photo', ['gallery' => $this->gallery, 'photo' => $other]))->assertNotFound();

    $this->gallery->update(['prints_enabled' => false]);
    get(route('shares.prints.photo', ['gallery' => $this->gallery, 'photo' => $this->photo]))->assertNotFound();
    get(route('shares.prints.cart', ['gallery' => $this->gallery]))->assertNotFound();

    $this->gallery->update(['prints_enabled' => true, 'is_shared' => false]);
    get(route('shares.prints.cart', ['gallery' => $this->gallery]))->assertNotFound();
});

it('adds to the cart from the photo page', function () {
    Livewire::test('pages::shares.prints.photo', ['gallery' => $this->gallery, 'photo' => $this->photo])
        ->assertSee('Select a product')
        ->call('chooseCategory', 'print')
        ->assertSee('Product description')
        ->set('copies', 2)
        ->call('add', 0.0, 0.0)
        ->assertSet('added', true);

    $line = app(PrintCart::class)->lines($this->gallery)->first();
    expect($line['copies'])->toBe(2)->and($line['crop']['x'])->toBe(0.0);
});

it('the photographer turns prints on per gallery from settings', function () {
    $owner = $this->gallery->team->owner;
    $this->gallery->update(['prints_enabled' => false]);

    Livewire::actingAs($owner)->test('pages::settings.prints')->call('togglePrints', $this->gallery->id);

    expect($this->gallery->fresh()->prints_enabled)->toBeTrue();
});

it("shows a cart button on gallery tiles only when the gallery sells prints", function () {
    $url = route("shares.show", ["gallery" => $this->gallery, "slug" => $this->gallery->slug]);

    get($url)->assertOk()->assertSee(route("shares.prints.photo", ["gallery" => $this->gallery, "photo" => $this->photo]), false);

    $this->gallery->update(["prints_enabled" => false]);
    get($url)->assertOk()->assertDontSee("data-order-prints", false);
});

it('framed prints carry the chosen frame color to the cart, the order and the lab', function () {
    $frame = PrintProduct::create(['sku' => 'GLOBAL-CFP-8x12', 'category' => 'framed', 'name' => 'Framed print',
        'width_in' => 8, 'height_in' => 12, 'attributes' => [], 'options' => ['color' => ['black', 'white', 'natural']], 'item_cost_cents' => 3700]);

    // unknown values fall back to the first choice
    expect($frame->resolveOptions(['color' => 'purple']))->toBe(['color' => 'black'])
        ->and($frame->labAttributes(['color' => 'natural']))->toBe(['color' => 'natural']);

    Livewire::test('pages::shares.prints.photo', ['gallery' => $this->gallery, 'photo' => $this->photo])
        ->call('chooseCategory', 'framed')
        ->assertSee('Frame color')
        ->call('setOption', 'color', 'white')
        ->call('add', 0.0, 0.0);

    $line = app(PrintCart::class)->lines($this->gallery)->first();
    expect($line['options'])->toBe(['color' => 'white']);

    app(PrintCheckout::class)->start($this->gallery);
    $item = PrintOrder::first()->items->first();

    expect($item->attributes)->toBe(['color' => 'white'])
        ->and($item->options)->toBe(['color' => 'white'])
        ->and($item->description)->toContain('White frame');
    Http::assertSent(fn ($r) => str_contains($r->url(), '/quotes') && data_get(json_decode($r->body(), true), 'items.0.attributes.color') === 'white');
});

it('a matted frame crops to the mat window, not the frame size', function () {
    $mat = PrintProduct::create(['sku' => 'GLOBAL-CFPM-8x12', 'category' => 'framed_mat', 'name' => 'Framed print with mat',
        'width_in' => 8, 'height_in' => 12, 'print_area' => ['w' => 1800, 'h' => 3000], 'item_cost_cents' => 4000]);

    expect(round($mat->aspectRatio(), 3))->toBe(1.667)          // 6x10 window
        ->and(PrintCrop::ppi($this->photo, $mat))->toBe(600);  // full 6000 px width over the 10" window
});

it('turns on Stripe Tax when configured and records the tax Stripe added', function () {
    config(['fork.prints.stripe_tax' => true]);
    app(PrintCart::class)->add($this->gallery, $this->photo, $this->product, 1, PrintCrop::make($this->photo, $this->product));
    app(PrintCheckout::class)->start($this->gallery);
    $order = PrintOrder::first(); // 500 + 756 = 1256 before tax

    expect($this->stripe->created[0]['automatic_tax'])->toBe(['enabled' => true]);

    $this->stripe->sessions['cs_test_1'] = ['id' => 'cs_test_1', 'payment_status' => 'paid', 'amount_total' => 1256 + 119,
        'total_details' => ['amount_tax' => 119], 'payment_intent' => 'pi_1', 'customer_details' => ['email' => 'c@example.com']];

    expect(app(PrintCheckout::class)->confirm($order, 'cs_test_1'))->toBeTrue();
    expect($order->fresh()->tax_cents)->toBe(119)->and($order->fresh()->total_cents)->toBe(1375);
});

it('still rejects a short payment when tax is involved', function () {
    app(PrintCart::class)->add($this->gallery, $this->photo, $this->product, 1, PrintCrop::make($this->photo, $this->product));
    app(PrintCheckout::class)->start($this->gallery);
    $this->stripe->sessions['cs_test_1'] = ['id' => 'cs_test_1', 'payment_status' => 'paid', 'amount_total' => 1200, 'total_details' => ['amount_tax' => 100]];

    expect(app(PrintCheckout::class)->confirm(PrintOrder::first(), 'cs_test_1'))->toBeFalse();
});
