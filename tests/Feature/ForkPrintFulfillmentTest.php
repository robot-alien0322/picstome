<?php

use App\Jobs\SubmitPrintOrder;
use App\Models\Gallery;
use App\Models\Photo;
use App\Models\PrintOrder;
use App\Models\PrintProduct;
use App\Notifications\PrintOrderCancelled;
use App\Notifications\PrintOrderShipped;
use App\Services\Prints\PrintFiles;
use App\Services\Prints\PrintFulfillment;
use App\Services\Prints\StripeCheckoutGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

use function Pest\Laravel\get;
use function Pest\Laravel\post;

uses(RefreshDatabase::class);

class RefundingStripeGateway extends StripeCheckoutGateway
{
    public array $refunds = [];

    public function refund(string $paymentIntent): string
    {
        $this->refunds[] = $paymentIntent;

        return 're_test_'.count($this->refunds);
    }
}

beforeEach(function () {
    config(['fork.prints.prodigi.env' => 'sandbox', 'fork.prints.prodigi.key' => 'test-key', 'app.url' => 'https://gallery.example.test']);
    Storage::fake('s3');
    $this->stripe = new RefundingStripeGateway;
    app()->instance(StripeCheckoutGateway::class, $this->stripe);

    // A real 600x400 JPEG original: left half red, right half blue
    $img = new Imagick;
    $img->newImage(600, 400, 'red');
    $draw = new ImagickDraw;
    $draw->setFillColor('blue');
    $draw->rectangle(300, 0, 600, 400);
    $img->drawImage($draw);
    $img->setImageFormat('jpeg');
    Storage::disk('s3')->put('photos/orig.jpg', $img->getImageBlob());

    $this->gallery = Gallery::factory()->create(['is_shared' => true, 'prints_enabled' => true]);
    $this->photo = Photo::factory()->for($this->gallery)->create(['path' => 'photos/orig.jpg', 'disk' => 's3', 'width' => 600, 'height' => 400, 'status' => 'processed']);
    $this->product = PrintProduct::create(['sku' => 'GLOBAL-PHO-8x10', 'category' => 'print', 'name' => 'Photo print',
        'width_in' => 8, 'height_in' => 10, 'attributes' => ['finish' => 'lustre'], 'item_cost_cents' => 200]);

    $this->order = PrintOrder::create([
        'team_id' => $this->gallery->team_id, 'gallery_id' => $this->gallery->id, 'status' => 'paid', 'paid_at' => now(),
        'customer_name' => 'Jane Client', 'customer_email' => 'client@example.com', 'customer_phone' => '+15045550100',
        'shipping_address' => ['line1' => '1 Main St', 'city' => 'New Orleans', 'state' => 'LA', 'postal_code' => '70116', 'country' => 'US'],
        'items_cents' => 1000, 'shipping_cents' => 756, 'total_cents' => 1756, 'lab_cost_cents' => 904,
        'stripe_session_id' => 'cs_test_1', 'stripe_payment_intent' => 'pi_123',
    ]);
    // 8x10 landscape crop on a 3:2 photo: right-hand 83% of the width
    $this->item = $this->order->items()->create([
        'photo_id' => $this->photo->id, 'print_product_id' => $this->product->id, 'sku' => 'GLOBAL-PHO-8x10',
        'attributes' => ['finish' => 'lustre'], 'description' => '8x10 Photo print · orig.jpg', 'copies' => 2,
        'unit_price_cents' => 500, 'crop' => ['x' => 0.166667, 'y' => 0.0, 'w' => 0.833333, 'h' => 1.0],
    ]);
});

it('approving queues the order for the lab', function () {
    Queue::fake();

    app(PrintFulfillment::class)->approve($this->order);

    expect($this->order->fresh()->status)->toBe('approved')->and($this->order->fresh()->approved_at)->not->toBeNull();
    Queue::assertPushed(SubmitPrintOrder::class, fn ($job) => $job->orderId === $this->order->id);
});

it('only paid (or failed) orders can be approved', function () {
    $this->order->update(['status' => 'pending_payment']);

    app(PrintFulfillment::class)->approve($this->order);
})->throws(RuntimeException::class);

it('makes the cropped print file and sends one Prodigi order', function () {
    Http::fake(['api.sandbox.prodigi.com/v4.0/orders' => Http::response(['outcome' => 'Created', 'order' => ['id' => 'ord_123', 'status' => ['stage' => 'InProgress']]])]);
    $this->order->update(['status' => 'approved']);

    app(PrintFulfillment::class)->submit($this->order->fresh());

    $order = $this->order->fresh();
    expect($order->status)->toBe('submitted')
        ->and($order->prodigi_order_id)->toBe('ord_123')
        ->and($order->prodigi_status)->toBe('InProgress');

    // the file is the client's crop at full resolution: 500x400, mostly blue on the right
    $path = $this->item->fresh()->print_file_path;
    $file = new Imagick;
    $file->readImageBlob(Storage::disk('s3')->get($path));
    expect([$file->getImageWidth(), $file->getImageHeight()])->toBe([500, 400]);

    Http::assertSent(function ($r) {
        $body = json_decode($r->body(), true);

        return str_ends_with($r->url(), '/v4.0/orders')
            && $body['idempotencyKey'] === $this->order->ulid
            && $body['recipient']['address']['townOrCity'] === 'New Orleans'
            && $body['recipient']['address']['postalOrZipCode'] === '70116'
            && $body['items'][0]['copies'] === 2
            && $body['items'][0]['attributes']['finish'] === 'lustre'
            && str_starts_with($body['items'][0]['assets'][0]['url'], 'https://gallery.example.test/prints/files/')
            && str_contains($body['callbackUrl'], '/prints/prodigi/callback/');
    });
});

it('marks the order failed with the reason when the lab refuses it', function () {
    Http::fake(['api.sandbox.prodigi.com/*' => Http::response(['outcome' => 'ValidationFailed', 'failures' => ['recipient.address' => 'bad']], 400)]);
    $this->order->update(['status' => 'approved']);

    app(PrintFulfillment::class)->submit($this->order->fresh());

    expect($this->order->fresh()->status)->toBe('failed')->and($this->order->fresh()->notes)->toContain('Prodigi refused');
});

it('serves print files only through a valid signed link', function () {
    app(PrintFiles::class)->render($this->item);
    $url = app(PrintFiles::class)->url($this->item->fresh());
    $path = parse_url($url, PHP_URL_PATH).'?'.parse_url($url, PHP_URL_QUERY);

    get($path)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
    get('/prints/files/'.$this->item->id)->assertForbidden();
    get(str_replace('signature=', 'signature=x', $path))->assertForbidden();
});

it('marks shipped with tracking and emails the client once', function () {
    Notification::fake();
    Http::fake(['api.sandbox.prodigi.com/v4.0/orders/ord_123' => Http::response(['order' => [
        'id' => 'ord_123', 'status' => ['stage' => 'Complete'],
        'shipments' => [['status' => 'Shipped', 'carrier' => ['name' => 'USPS', 'service' => 'Ground'], 'tracking' => ['number' => '9400', 'url' => 'https://track.example/9400']]],
    ]])]);
    $this->order->update(['status' => 'submitted', 'prodigi_order_id' => 'ord_123']);

    app(PrintFulfillment::class)->refresh($this->order->fresh());
    app(PrintFulfillment::class)->refresh($this->order->fresh());

    $order = $this->order->fresh();
    expect($order->status)->toBe('shipped')
        ->and($order->tracking[0]['number'])->toBe('9400')
        ->and($order->shipped_email_at)->not->toBeNull();
    Notification::assertSentOnDemandTimes(PrintOrderShipped::class, 1);
});

it('cancel refunds the client in full, cancelling at the lab first when sent', function () {
    Notification::fake();
    Http::fake(['api.sandbox.prodigi.com/v4.0/orders/ord_123/actions/cancel' => Http::response(['outcome' => 'Cancelled'])]);
    $this->order->update(['status' => 'submitted', 'prodigi_order_id' => 'ord_123']);

    app(PrintFulfillment::class)->cancel($this->order->fresh(), 'Photo out of focus');

    $order = $this->order->fresh();
    expect($order->status)->toBe('cancelled')
        ->and($order->stripe_refund_id)->toBe('re_test_1')
        ->and($this->stripe->refunds)->toBe(['pi_123']);
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/orders/ord_123/actions/cancel'));
    Notification::assertSentOnDemand(PrintOrderCancelled::class);
});

it('does not refund when the lab can no longer cancel', function () {
    Http::fake(['api.sandbox.prodigi.com/*' => Http::response(['outcome' => 'FailedToCancel'], 200)]);
    $this->order->update(['status' => 'submitted', 'prodigi_order_id' => 'ord_123']);

    expect(fn () => app(PrintFulfillment::class)->cancel($this->order->fresh()))->toThrow(RuntimeException::class);
    expect($this->stripe->refunds)->toBeEmpty()->and($this->order->fresh()->status)->toBe('submitted');
});

it('prodigi callbacks need the secret token and re-read the order from the API', function () {
    Http::fake(['api.sandbox.prodigi.com/v4.0/orders/ord_123' => Http::response(['order' => ['id' => 'ord_123', 'status' => ['stage' => 'InProgress'], 'shipments' => []]])]);
    $this->order->update(['status' => 'submitted', 'prodigi_order_id' => 'ord_123']);

    post('/prints/prodigi/callback/wrong', ['data' => ['order' => ['id' => 'ord_123']]])->assertNotFound();

    $token = app(PrintFulfillment::class)->callbackToken();
    post('/prints/prodigi/callback/'.$token, ['data' => ['order' => ['id' => 'ord_123', 'status' => ['stage' => 'Complete']]]])->assertNoContent();

    // the payload said Complete, but the API says InProgress: the API wins
    expect($this->order->fresh()->status)->toBe('submitted')->and($this->order->fresh()->status_checked_at)->not->toBeNull();
});

it('the stripe webhook is off without a secret and checks signatures', function () {
    post('/prints/stripe/webhook', [])->assertNotFound();

    config(['fork.prints.stripe_webhook_secret' => 'whsec_test']);
    $this->call('POST', '/prints/stripe/webhook', [], [], [], ['HTTP_STRIPE_SIGNATURE' => 't=1,v1=bad', 'CONTENT_TYPE' => 'application/json'], '{}')
        ->assertStatus(400);
});

it('the orders page shows only my team\'s orders and approves them', function () {
    Queue::fake();
    $owner = $this->gallery->team->owner;
    $other = PrintOrder::create(['team_id' => Gallery::factory()->create()->team_id, 'status' => 'paid', 'items_cents' => 1, 'shipping_cents' => 1, 'total_cents' => 2, 'customer_name' => 'Someone Else']);

    Livewire::actingAs($owner)->test('pages::prints.orders')
        ->assertSee('Jane Client')
        ->assertDontSee('Someone Else')
        ->call('approve', $this->order->id);

    expect($this->order->fresh()->status)->toBe('approved');

    Livewire::actingAs($owner)->test('pages::prints.orders')->call('approve', $other->id)->assertStatus(404);
    expect($other->fresh()->status)->toBe('paid');
});
