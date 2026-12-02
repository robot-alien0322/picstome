<?php

use App\Models\Gallery;
use App\Models\Photo;
use App\Models\PrintOrder;
use App\Models\PrintPriceSheet;
use App\Models\PrintProduct;
use App\Notifications\PrintOrderCancelled;
use App\Notifications\PrintOrderPaid;
use App\Notifications\PrintOrderReceived;
use App\Services\Prints\PrintCart;
use App\Services\Prints\PrintCheckout;
use App\Services\Prints\PrintCrop;
use App\Services\Prints\PrintFulfillment;
use App\Services\Prints\StripeCheckoutGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

use function Pest\Laravel\artisan;
use function Pest\Laravel\get;

uses(RefreshDatabase::class);

class WindowStripeGateway extends StripeCheckoutGateway
{
    public array $created = [];

    public array $sessions = [];

    public array $customers = [];

    public array $refunds = [];

    /** payment intent => when Stripe releases it */
    public array $available = [];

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

    public function createCustomer(array $params): string
    {
        $this->customers[] = $params;

        return 'cus_test_'.count($this->customers);
    }

    public function refund(string $paymentIntent): string
    {
        $this->refunds[] = $paymentIntent;

        return 're_test_'.count($this->refunds);
    }

    public function fundsAvailableAt(string $paymentIntent): ?Carbon
    {
        return $this->available[$paymentIntent] ?? null;
    }

    /** Pretend the client paid session $id in full. */
    public function pay(string $id, PrintOrder $order, string $intent, bool $withAddress = true): void
    {
        $this->sessions[$id] = array_filter([
            'id' => $id, 'payment_status' => 'paid', 'amount_total' => $order->fresh()->total_cents, 'payment_intent' => $intent,
            'customer_details' => ['email' => 'client@example.com', 'name' => 'Jane Client'],
            'collected_information' => $withAddress ? ['shipping_details' => ['name' => 'Jane Client', 'address' => ['line1' => '1 Main St', 'city' => 'New Orleans', 'state' => 'LA', 'postal_code' => '70116', 'country' => 'US']]] : null,
        ]);
    }
}

beforeEach(function () {
    config(['fork.prints.prodigi.env' => 'sandbox', 'fork.prints.prodigi.key' => 'test-key', 'fork.prints.shipping_method' => 'Budget',
        'fork.prints.stripe_tax' => false, 'fork.prints.cancel_hours' => 72, 'fork.prints.auto_submit' => true]);
    Http::fake(['api.sandbox.prodigi.com/*' => Http::response(['outcome' => 'Created', 'quotes' => [['costSummary' => [
        'items' => ['amount' => '2.00'], 'shipping' => ['amount' => '7.04'], 'totalCost' => ['amount' => '9.04'],
    ]]]])]);
    Notification::fake();
    $this->stripe = new WindowStripeGateway;
    app()->instance(StripeCheckoutGateway::class, $this->stripe);

    $this->gallery = Gallery::factory()->create(['is_shared' => true, 'prints_enabled' => true]);
    PrintPriceSheet::create(['team_id' => $this->gallery->team_id, 'name' => 'Standard', 'is_default' => true,
        'mode' => 'cost_plus', 'markup_percent' => 100, 'markup_cents' => 0, 'rounding' => 'dollar']);
    $this->product = PrintProduct::create(['sku' => 'GLOBAL-PHO-8x10', 'category' => 'print', 'name' => 'Photo print',
        'width_in' => 8, 'height_in' => 10, 'attributes' => ['finish' => 'lustre'], 'item_cost_cents' => 200]);
    $this->photo = Photo::factory()->for($this->gallery)->create(['name' => 'DSC0001.jpg', 'width' => 6000, 'height' => 4000, 'status' => 'processed']);

    // A paid order: 1 x 8x10 ($5) + shipping $7.56 = $12.56
    $this->buy = function (string $intent = 'pi_1'): PrintOrder {
        app(PrintCart::class)->add($this->gallery, $this->photo, $this->product, 1, PrintCrop::make($this->photo, $this->product));
        app(PrintCheckout::class)->start($this->gallery);
        $order = PrintOrder::latest('id')->first();
        $session = $order->stripe_session_id;
        $this->stripe->pay($session, $order, $intent, withAddress: $order->parent_id === null);
        get(route('shares.prints.order', ['gallery' => $this->gallery, 'order' => $order]).'?session_id='.$session)->assertOk();

        return $order->fresh();
    };
});

it('gives a paid order a 72-hour window and emails the client the deadline', function () {
    $order = ($this->buy)();

    expect($order->status)->toBe('paid')
        ->and(round($order->paid_at->diffInHours($order->cancel_until)))->toEqual(72.0)
        ->and($order->inCancelWindow())->toBeTrue();
    Notification::assertSentOnDemand(PrintOrderReceived::class, fn ($n) => $n->order->is($order) && ! $n->added);
    Notification::assertSentTo($this->gallery->team->owner, PrintOrderPaid::class);

    get(route('shares.prints.order', ['gallery' => $this->gallery, 'order' => $order]))
        ->assertSee('Add more prints')->assertSee('Cancel order')->assertSee('full refund');
});

it('lets the client cancel inside the window for a full refund', function () {
    $order = ($this->buy)();

    Livewire::test('pages::shares.prints.order', ['gallery' => $this->gallery, 'order' => $order])
        ->call('cancelOrder')
        ->assertSee('cancelled');

    expect($order->fresh()->status)->toBe('cancelled')
        ->and($order->fresh()->refunded_at)->not->toBeNull()
        ->and($this->stripe->refunds)->toBe(['pi_1']);
    Notification::assertSentOnDemand(PrintOrderCancelled::class);
});

it('closes the window after 72 hours', function () {
    $order = ($this->buy)();
    $this->travel(73)->hours();

    expect(fn () => app(PrintFulfillment::class)->cancelByClient($order->fresh()))->toThrow(RuntimeException::class);
    expect($this->stripe->refunds)->toBeEmpty()->and($order->fresh()->status)->toBe('paid');

    get(route('shares.prints.order', ['gallery' => $this->gallery, 'order' => $order]))
        ->assertOk()->assertDontSee('data-cancel-window', false);
});

it('sends orders to the lab after the window, once Stripe has paid out, skipping held ones', function () {
    Queue::fake();
    $mk = fn (string $pi, array $extra = []) => PrintOrder::create(array_merge([
        'team_id' => $this->gallery->team_id, 'gallery_id' => $this->gallery->id, 'status' => 'paid', 'paid_at' => now()->subDays(4),
        'cancel_until' => now()->subDay(), 'items_cents' => 500, 'shipping_cents' => 756, 'total_cents' => 1256, 'stripe_payment_intent' => $pi,
    ], $extra));
    $open = $mk('pi_open', ['cancel_until' => now()->addHour()]);
    $waiting = $mk('pi_wait');
    $due = $mk('pi_due');
    $held = $mk('pi_held', ['held_at' => now()]);
    $this->stripe->available = ['pi_wait' => now()->addDay(), 'pi_due' => now()->subHour()];

    artisan('prints:send-due')->assertSuccessful();

    expect($due->fresh()->status)->toBe('approved')
        ->and($open->fresh()->status)->toBe('paid')
        ->and($held->fresh()->status)->toBe('paid')
        ->and($waiting->fresh()->status)->toBe('paid')
        ->and($waiting->fresh()->funds_available_at)->not->toBeNull();

    $this->travel(25)->hours();
    artisan('prints:send-due')->assertSuccessful();
    expect($waiting->fresh()->status)->toBe('approved')->and($held->fresh()->status)->toBe('paid');
});

it('leaves orders for approval when automatic sending is off', function () {
    Queue::fake();
    config(['fork.prints.auto_submit' => false]);
    $order = ($this->buy)();
    $this->travel(80)->hours();

    artisan('prints:send-due')->assertSuccessful();

    expect($order->fresh()->status)->toBe('paid');
});

it('adds prints to an order in its window: same box, one lab order, both payments refunded on cancel', function () {
    $order = ($this->buy)('pi_1');
    expect($order->total_cents)->toBe(1256);

    Livewire::test('pages::shares.prints.order', ['gallery' => $this->gallery, 'order' => $order])
        ->call('addMore')->assertRedirect(route('shares.show', ['gallery' => $this->gallery, 'slug' => $this->gallery->slug]));
    Livewire::test('pages::shares.prints.cart', ['gallery' => $this->gallery])->assertSee('Adding to order '.$order->number());

    $addon = ($this->buy)('pi_2');
    $params = $this->stripe->created[1];

    // no second address form; the same-box shipping adds nothing here; tax would use the original address
    expect($params)->not->toHaveKey('shipping_address_collection')
        ->and($params['customer'])->toBe('cus_test_1')
        ->and($this->stripe->customers[0]['shipping']['address']['city'])->toBe('New Orleans')
        ->and($params['shipping_options'][0]['shipping_rate_data']['fixed_amount']['amount'])->toBe(0)
        ->and($addon->status)->toBe('merged');

    $order->refresh();
    expect($order->items)->toHaveCount(2)
        ->and($order->total_cents)->toBe(1756)
        ->and($order->items_cents)->toBe(1000)
        ->and($order->status)->toBe('paid');
    Notification::assertSentOnDemand(PrintOrderReceived::class, fn ($n) => $n->added && $n->order->is($order));

    get(route('shares.prints.order', ['gallery' => $this->gallery, 'order' => $addon]))->assertSee('Added to your order');

    app(PrintFulfillment::class)->cancelByClient($order);
    expect($this->stripe->refunds)->toBe(['pi_1', 'pi_2'])
        ->and($order->fresh()->status)->toBe('cancelled')
        ->and($addon->fresh()->status)->toBe('cancelled');

    // the add-on's own link shows the whole (cancelled) order, not an empty one
    get(route('shares.prints.order', ['gallery' => $this->gallery, 'order' => $addon]))
        ->assertSee($order->number().' cancelled')->assertSee('DSC0001.jpg');
});

it('an add-on paid after its order left for the lab ships as its own order', function () {
    Queue::fake();
    $order = ($this->buy)('pi_1');
    app(PrintCheckout::class)->startAdding($order);
    app(PrintCart::class)->add($this->gallery, $this->photo, $this->product, 1, PrintCrop::make($this->photo, $this->product));
    app(PrintCheckout::class)->start($this->gallery);
    $addon = PrintOrder::latest('id')->first();

    app(PrintFulfillment::class)->approve($order); // the window ended meanwhile
    $this->stripe->pay($addon->stripe_session_id, $addon, 'pi_2', withAddress: false);
    app(PrintCheckout::class)->confirm($addon, $addon->stripe_session_id);

    $addon->refresh();
    expect($addon->status)->toBe('paid')
        ->and($addon->parent_id)->toBeNull()
        ->and($addon->shipping_address['city'])->toBe('New Orleans')
        ->and($addon->notes)->toContain('already gone to the lab')
        ->and($order->fresh()->items)->toHaveCount(1);
});

it('the photographer can hold an order so it does not go out on its own', function () {
    Queue::fake();
    $order = ($this->buy)();
    $owner = $this->gallery->team->owner;

    Livewire::actingAs($owner)->test('pages::prints.orders')
        ->assertSee('Client can add or cancel')
        ->call('hold', $order->id)
        ->assertSee('On hold');

    $this->travel(80)->hours();
    artisan('prints:send-due');
    expect($order->fresh()->status)->toBe('paid');

    Livewire::actingAs($owner)->test('pages::prints.orders')->call('hold', $order->id, false);
    artisan('prints:send-due');
    expect($order->fresh()->status)->toBe('approved');
});
