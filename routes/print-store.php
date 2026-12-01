<?php

use App\Http\Middleware\PasswordProtectGallery;
use App\Models\PrintOrder;
use App\Models\PrintOrderItem;
use App\Services\Prints\PrintCheckout;
use App\Services\Prints\PrintFiles;
use App\Services\Prints\PrintFulfillment;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

// Print store (Eugene fork)
Route::livewire('/settings/prints', 'pages::settings.prints')->name('settings.prints')->middleware(['auth', 'verified']);
Route::livewire('/prints/orders', 'pages::prints.orders')->name('prints.orders')->middleware(['auth', 'verified']);

// Client side: order prints from a shared gallery
Route::livewire('/shares/{gallery:ulid}/prints/cart', 'pages::shares.prints.cart')->name('shares.prints.cart')->middleware([PasswordProtectGallery::class]);
Route::livewire('/shares/{gallery:ulid}/prints/orders/{order:ulid}', 'pages::shares.prints.order')->name('shares.prints.order')->middleware([PasswordProtectGallery::class])->withoutScopedBindings();
Route::livewire('/shares/{gallery:ulid}/prints/photos/{photo}', 'pages::shares.prints.photo')->name('shares.prints.photo')->middleware([PasswordProtectGallery::class]);

// The lab downloads print files through signed, expiring links (no login).
Route::get('/prints/files/{item}', function (PrintOrderItem $item) {
    abort_unless($item->print_file_path && Storage::disk(PrintFiles::DISK)->exists($item->print_file_path), 404);

    return Storage::disk(PrintFiles::DISK)->response($item->print_file_path, $item->id.'.jpg', [
        'Content-Type' => 'image/jpeg',
        'Cache-Control' => 'private, no-store',
    ]);
})->name('prints.file')->middleware('signed:relative');

// Prodigi status callbacks: the payload is only a hint; the order is re-read from Prodigi's API.
Route::post('/prints/prodigi/callback/{token}', function (Request $request, string $token, PrintFulfillment $fulfillment) {
    abort_unless(hash_equals($fulfillment->callbackToken(), $token), 404);

    $id = $request->input('data.order.id') ?? $request->input('order.id');
    if ($id && ($order = PrintOrder::where('prodigi_order_id', $id)->first())) {
        try {
            $fulfillment->refresh($order);
        } catch (Throwable $e) {
            Log::warning("Prodigi callback for {$id}: {$e->getMessage()}");
        }
    }

    return response()->noContent();
})->name('prints.prodigi.callback')->withoutMiddleware(ValidateCsrfToken::class);

// Stripe webhook (backup for the return page): checkout.session.completed marks the order paid.
Route::post('/prints/stripe/webhook', function (Request $request, PrintCheckout $checkout) {
    $secret = (string) config('fork.prints.stripe_webhook_secret');
    abort_if($secret === '', 404);

    try {
        $event = \Stripe\Webhook::constructEvent($request->getContent(), (string) $request->header('Stripe-Signature'), $secret);
    } catch (Throwable) {
        abort(400);
    }

    if (in_array($event->type, ['checkout.session.completed', 'checkout.session.async_payment_succeeded'], true)) {
        $session = $event->data->object;
        $ulid = $session->metadata->print_order ?? null;
        if ($ulid && ($order = PrintOrder::where('ulid', $ulid)->first())) {
            $checkout->confirm($order, $session->id);
        }
    }

    return response()->noContent();
})->name('prints.stripe.webhook')->withoutMiddleware(ValidateCsrfToken::class);
