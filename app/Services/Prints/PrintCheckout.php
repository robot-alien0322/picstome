<?php

namespace App\Services\Prints;

use App\Models\Gallery;
use App\Models\PrintOrder;
use App\Notifications\PrintOrderPaid;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Cart -> Stripe Checkout -> paid order (Eugene fork print store).
 * Prices come from the gallery's sheet and shipping from a live Prodigi quote, never from the browser.
 */
class PrintCheckout
{
    /** Stripe tax codes: tangible goods (prints, frames, canvas) and shipping. */
    public const TAX_CODE_PRINTS = 'txcd_99999999';

    public const TAX_CODE_SHIPPING = 'txcd_92010001';

    public function __construct(
        protected PrintCart $cart,
        protected PrintPricing $pricing,
        protected ProdigiClient $prodigi,
        protected StripeCheckoutGateway $stripe,
    ) {}

    public function shippingMethod(): string
    {
        return (string) config('fork.prints.shipping_method', 'Budget');
    }

    /**
     * Lab quote for the cart (cached briefly so the cart page doesn't re-quote on every keystroke).
     *
     * @return array{items_cents: int, shipping_cents: int, total_cents: int}
     */
    public function quote(Collection $lines): array
    {
        $items = $lines->map(fn ($l) => ['sku' => $l['product']->sku, 'copies' => $l['copies'], 'attributes' => $l['product']->labAttributes($l['options'] ?? [])])->values()->all();
        $key = 'prints.quote.'.md5(json_encode([$items, $this->shippingMethod(), $this->prodigi->env()]));

        return Cache::remember($key, now()->addMinutes(10), fn () => $this->prodigi->quote($items, $this->shippingMethod()));
    }

    /** @return array{items_cents: int, shipping_cents: int, total_cents: int, lab_cents: int} */
    public function totals(Collection $lines): array
    {
        $quote = $this->quote($lines);
        $items = (int) $lines->sum('total_cents');
        $shipping = $this->pricing->shippingCharge($quote['shipping_cents']);

        return ['items_cents' => $items, 'shipping_cents' => $shipping, 'total_cents' => $items + $shipping, 'lab_cents' => $quote['total_cents']];
    }

    /** Create the order and its Stripe Checkout session; returns the URL to send the visitor to. */
    public function start(Gallery $gallery): string
    {
        $lines = $this->cart->lines($gallery);
        if ($lines->isEmpty()) {
            throw new RuntimeException('Your cart is empty.');
        }

        $totals = $this->totals($lines);

        $order = DB::transaction(function () use ($gallery, $lines, $totals) {
            $order = PrintOrder::create([
                'team_id' => $gallery->team_id,
                'gallery_id' => $gallery->id,
                'status' => 'pending_payment',
                'shipping_method' => $this->shippingMethod(),
                'items_cents' => $totals['items_cents'],
                'shipping_cents' => $totals['shipping_cents'],
                'total_cents' => $totals['total_cents'],
                'lab_cost_cents' => $totals['lab_cents'],
            ]);

            foreach ($lines as $line) {
                $order->items()->create([
                    'photo_id' => $line['photo']->id,
                    'print_product_id' => $line['product']->id,
                    'sku' => $line['product']->sku,
                    'attributes' => $line['product']->labAttributes($line['options'] ?? []),
                    'options' => $line['options'] ?? [],
                    'description' => $this->describe($line),
                    'copies' => $line['copies'],
                    'unit_price_cents' => $line['unit_cents'],
                    'crop' => $line['crop'],
                ]);
            }

            return $order;
        });

        $lineItems = $lines->map(fn ($line) => [
            'quantity' => $line['copies'],
            'price_data' => [
                'currency' => 'usd',
                'unit_amount' => $line['unit_cents'],
                'product_data' => ['name' => $this->describe($line), 'tax_code' => self::TAX_CODE_PRINTS],
                'tax_behavior' => 'exclusive',
            ],
        ])->values()->all();

        $params = [
            'mode' => 'payment',
            'line_items' => $lineItems,
            // Shipping as a shipping rate (not a line item) so Stripe Tax treats it as shipping.
            'shipping_options' => [['shipping_rate_data' => [
                'type' => 'fixed_amount',
                'display_name' => 'Shipping',
                'fixed_amount' => ['amount' => $totals['shipping_cents'], 'currency' => 'usd'],
                'tax_behavior' => 'exclusive',
                'tax_code' => self::TAX_CODE_SHIPPING,
            ]]],
            'shipping_address_collection' => ['allowed_countries' => ['US']],
            'phone_number_collection' => ['enabled' => true],
            'client_reference_id' => $order->ulid,
            'metadata' => ['print_order' => $order->ulid, 'gallery' => (string) $gallery->id],
            'success_url' => route('shares.prints.order', ['gallery' => $gallery, 'order' => $order]).'?session_id={CHECKOUT_SESSION_ID}',
            'cancel_url' => route('shares.prints.cart', ['gallery' => $gallery]),
        ];

        // Sales tax: Stripe Tax works it out from the shipping address (only where you're registered).
        if (config('fork.prints.stripe_tax')) {
            $params['automatic_tax'] = ['enabled' => true];
        }

        $session = $this->stripe->createSession($params);

        $order->update(['stripe_session_id' => $session['id']]);

        return $session['url'];
    }

    /**
     * Mark an order paid if Stripe says its session is paid for the right amount. Safe to call twice
     * (return page and webhook). Returns true when the order is paid (now or already).
     */
    public function confirm(PrintOrder $order, string $sessionId): bool
    {
        if ($order->status !== 'pending_payment') {
            return $order->paid_at !== null;
        }

        if (! $order->stripe_session_id || ! hash_equals($order->stripe_session_id, $sessionId)) {
            return false;
        }

        try {
            $session = $this->stripe->retrieveSession($sessionId);
        } catch (Throwable $e) {
            Log::warning("Print order {$order->ulid}: could not read Stripe session: {$e->getMessage()}");

            return false;
        }

        // Paid in full: what we asked for, plus whatever sales tax Stripe added.
        $tax = (int) ($session['total_details']['amount_tax'] ?? 0);
        if (($session['payment_status'] ?? null) !== 'paid' || (int) ($session['amount_total'] ?? 0) - $tax !== $order->total_cents) {
            return false;
        }

        $details = $session['customer_details'] ?? [];
        $shipping = $session['collected_information']['shipping_details'] ?? $session['shipping_details'] ?? null;
        $address = $shipping['address'] ?? $details['address'] ?? null;

        $updated = PrintOrder::where('id', $order->id)->where('status', 'pending_payment')->update([
            'status' => 'paid',
            'paid_at' => now(),
            'tax_cents' => $tax,
            'total_cents' => $order->total_cents + $tax,
            'customer_email' => $details['email'] ?? null,
            'customer_name' => $shipping['name'] ?? $details['name'] ?? null,
            'customer_phone' => $details['phone'] ?? null,
            'shipping_address' => $address ? json_encode($address) : null,
            'stripe_payment_intent' => is_string($session['payment_intent'] ?? null) ? $session['payment_intent'] : null,
        ]);

        if ($updated) {
            $order->refresh();
            Log::info("Print order {$order->number()} paid: {$order->total_cents} cents, gallery #{$order->gallery_id}");
            try {
                $order->team?->owner?->notify(new PrintOrderPaid($order));
            } catch (Throwable $e) {
                Log::warning("Print order {$order->number()}: owner notification failed: {$e->getMessage()}");
            }
        }

        return true;
    }

    /** "8x10 Photo print · DSC01234.jpg" */
    public function describe(array $line): string
    {
        $options = \App\Models\PrintProduct::describeOptions($line['options'] ?? []);

        return $line['product']->sizeLabel().' '.$line['product']->name.($options ? ' ('.$options.')' : '').' · '.$line['photo']->name;
    }
}
