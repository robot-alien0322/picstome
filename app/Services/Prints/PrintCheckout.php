<?php

namespace App\Services\Prints;

use App\Models\Gallery;
use App\Models\PrintOrder;
use App\Models\PrintOrderItem;
use App\Notifications\PrintOrderPaid;
use App\Notifications\PrintOrderReceived;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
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
    public function quote(Collection $lines, array $extra = []): array
    {
        $items = $lines->map(fn ($l) => ['sku' => $l['product']->sku, 'copies' => $l['copies'], 'attributes' => $l['product']->labAttributes($l['options'] ?? [])])->values()->all();
        $items = array_merge($extra, $items);
        $key = 'prints.quote.'.md5(json_encode([$items, $this->shippingMethod(), $this->prodigi->env()]));

        return Cache::remember($key, now()->addMinutes(10), fn () => $this->prodigi->quote($items, $this->shippingMethod()));
    }

    /**
     * Prices for the cart. When adding to an order that hasn't gone to the lab yet, the prints ship in the
     * same box: shipping is only what the bigger box adds (often nothing), and the lab cost is the difference.
     *
     * @return array{items_cents: int, shipping_cents: int, total_cents: int, lab_cents: int}
     */
    public function totals(Collection $lines, ?PrintOrder $addTo = null): array
    {
        $items = (int) $lines->sum('total_cents');

        if ($addTo) {
            $existing = $addTo->items->map(fn (PrintOrderItem $i) => ['sku' => $i->sku, 'copies' => $i->copies, 'attributes' => $i->attributes ?? []])->all();
            $quote = $this->quote($lines, $existing);
            $shipping = max(0, $this->pricing->shippingCharge($quote['shipping_cents']) - $addTo->shipping_cents);

            return ['items_cents' => $items, 'shipping_cents' => $shipping, 'total_cents' => $items + $shipping,
                'lab_cents' => max(0, $quote['total_cents'] - (int) $addTo->lab_cost_cents)];
        }

        $quote = $this->quote($lines);
        $shipping = $this->pricing->shippingCharge($quote['shipping_cents']);

        return ['items_cents' => $items, 'shipping_cents' => $shipping, 'total_cents' => $items + $shipping, 'lab_cents' => $quote['total_cents']];
    }

    public static function cancelHours(): int
    {
        return max(0, (int) config('fork.prints.cancel_hours', 72));
    }

    protected function addKey(Gallery $gallery): string
    {
        return 'prints.add_to.'.$gallery->id;
    }

    /** The client tapped "Add more prints" on an order still in its window: the next checkout joins it. */
    public function startAdding(PrintOrder $order): void
    {
        if (! $order->inCancelWindow() || $order->parent_id) {
            throw new RuntimeException(__('This order has already gone to the lab.'));
        }
        session([$this->addKey($order->gallery) => $order->ulid]);
    }

    public function stopAdding(Gallery $gallery): void
    {
        session()->forget($this->addKey($gallery));
    }

    /** The order this visitor's cart is being added to, if it can still take more prints. */
    public function addTarget(Gallery $gallery): ?PrintOrder
    {
        $ulid = session($this->addKey($gallery));
        if (! $ulid) {
            return null;
        }

        $order = PrintOrder::where('ulid', $ulid)->where('gallery_id', $gallery->id)->whereNull('parent_id')->first();
        if (! $order || ! $order->inCancelWindow()) {
            $this->stopAdding($gallery);

            return null;
        }

        return $order;
    }

    /** Create the order and its Stripe Checkout session; returns the URL to send the visitor to. */
    public function start(Gallery $gallery): string
    {
        $lines = $this->cart->lines($gallery);
        if ($lines->isEmpty()) {
            throw new RuntimeException('Your cart is empty.');
        }

        $addTo = $this->addTarget($gallery);
        $totals = $this->totals($lines, $addTo);

        $order = DB::transaction(function () use ($gallery, $lines, $totals, $addTo) {
            $order = PrintOrder::create([
                'team_id' => $gallery->team_id,
                'gallery_id' => $gallery->id,
                'parent_id' => $addTo?->id,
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
                'display_name' => $addTo ? 'Shipping (in the same box as order '.$addTo->number().')' : 'Shipping',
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

        // Adding to an order: it ships to the same address, so don't ask for it again. A Stripe customer
        // carrying that address lets Stripe Tax work out the tax from it.
        if ($addTo) {
            unset($params['shipping_address_collection'], $params['phone_number_collection']);
            $address = $addTo->shipping_address ?? [];
            $params['customer'] = $this->stripe->createCustomer(array_filter([
                'name' => $addTo->customer_name,
                'email' => $addTo->customer_email,
                'phone' => $addTo->customer_phone,
                'address' => $address ?: null,
                'shipping' => $address ? ['name' => $addTo->customer_name ?: 'Customer', 'address' => $address] : null,
                'metadata' => ['print_order' => $addTo->ulid],
            ]));
            $params['metadata']['add_to'] = $addTo->ulid;
        }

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
        $parent = $order->parent_id ? PrintOrder::find($order->parent_id) : null;
        // An add-on ships with its order, so the address (and the name on it) come from there.
        $address = $parent ? $parent->shipping_address : ($shipping['address'] ?? $details['address'] ?? null);

        $updated = PrintOrder::where('id', $order->id)->where('status', 'pending_payment')->update([
            'status' => 'paid',
            'paid_at' => now(),
            'cancel_until' => now()->addHours(self::cancelHours()),
            'tax_cents' => $tax,
            'total_cents' => $order->total_cents + $tax,
            'customer_email' => $details['email'] ?? $parent?->customer_email,
            'customer_name' => $parent?->customer_name ?? $shipping['name'] ?? $details['name'] ?? null,
            'customer_phone' => $details['phone'] ?? $parent?->customer_phone,
            'shipping_address' => $address ? json_encode($address) : null,
            'stripe_payment_intent' => is_string($session['payment_intent'] ?? null) ? $session['payment_intent'] : null,
        ]);

        if ($updated) {
            $order->refresh();
            Log::info("Print order {$order->number()} paid: {$order->total_cents} cents, gallery #{$order->gallery_id}");

            $target = $order;
            if ($parent) {
                $target = $this->mergeInto($order, $parent) ? $parent->fresh() : $order->fresh();
            }
            $this->notifyPaid($target, $target->is($order) ? null : $order);
        }

        return true;
    }

    /**
     * Fold a paid add-on into its order: the items move over and the totals add up, so the lab gets one
     * order in one box. If the order already left for the lab, the add-on becomes an order of its own.
     */
    protected function mergeInto(PrintOrder $addon, PrintOrder $parent): bool
    {
        $merged = DB::transaction(function () use ($addon, $parent) {
            $claimed = PrintOrder::where('id', $parent->id)->where('status', 'paid')->where('cancel_until', '>', now())->update([
                'items_cents' => DB::raw('items_cents + '.(int) $addon->items_cents),
                'shipping_cents' => DB::raw('shipping_cents + '.(int) $addon->shipping_cents),
                'tax_cents' => DB::raw('tax_cents + '.(int) $addon->tax_cents),
                'total_cents' => DB::raw('total_cents + '.(int) $addon->total_cents),
                'lab_cost_cents' => DB::raw('coalesce(lab_cost_cents, 0) + '.(int) $addon->lab_cost_cents),
            ]);
            if (! $claimed) {
                return false;
            }

            PrintOrderItem::where('print_order_id', $addon->id)->update(['print_order_id' => $parent->id]);
            $addon->update(['status' => 'merged', 'cancel_until' => null]);

            return true;
        });

        if (! $merged) {
            $addon->update(['parent_id' => null, 'notes' => __('Bought as an add-on to :number, which had already gone to the lab, so it ships on its own. Shipping was charged as an add-on.', ['number' => $parent->number()])]);
            Log::info("Print order {$addon->number()}: add-on to {$parent->number()} became its own order");
        }

        return $merged;
    }

    /** Email the photographer and the client. A failed email never undoes a payment. */
    protected function notifyPaid(PrintOrder $order, ?PrintOrder $addon = null): void
    {
        try {
            $order->team?->owner?->notify(new PrintOrderPaid($order, $addon));
        } catch (Throwable $e) {
            Log::warning("Print order {$order->number()}: owner notification failed: {$e->getMessage()}");
        }

        try {
            if ($order->customer_email) {
                Notification::route('mail', $order->customer_email)->notify(new PrintOrderReceived($order, $addon !== null));
            }
        } catch (Throwable $e) {
            Log::warning("Print order {$order->number()}: client confirmation failed: {$e->getMessage()}");
        }
    }

    /** "8x10 Photo print · DSC01234.jpg" */
    public function describe(array $line): string
    {
        $options = \App\Models\PrintProduct::describeOptions($line['options'] ?? []);

        return $line['product']->sizeLabel().' '.$line['product']->name.($options ? ' ('.$options.')' : '').' · '.$line['photo']->name;
    }
}
