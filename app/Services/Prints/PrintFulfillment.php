<?php

namespace App\Services\Prints;

use App\Jobs\SubmitPrintOrder;
use App\Models\PrintOrder;
use App\Notifications\PrintOrderCancelled;
use App\Notifications\PrintOrderShipped;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use RuntimeException;
use Throwable;

/**
 * After payment (Eugene fork print store): the client has a window (72h by default) to add prints or
 * cancel; then, once Stripe has released the money, the order goes to Prodigi on its own (or when the
 * photographer approves it). Status and tracking come back by callback (and an hourly check); cancel = refund.
 */
class PrintFulfillment
{
    public function __construct(
        protected ProdigiClient $prodigi,
        protected PrintFiles $files,
        protected StripeCheckoutGateway $stripe,
    ) {}

    /** Approve a paid order and queue it for the lab. */
    public function approve(PrintOrder $order): void
    {
        // Conditional update: a client cancelling at the same moment can't end up both cancelled and at the lab.
        $claimed = PrintOrder::where('id', $order->id)->whereIn('status', ['paid', 'failed'])
            ->update(['status' => 'approved', 'approved_at' => $order->approved_at ?? now(), 'held_at' => null, 'notes' => null]);
        if (! $claimed) {
            throw new RuntimeException(__('Only paid orders can be approved.'));
        }

        $order->refresh();
        SubmitPrintOrder::dispatch($order->id);
    }

    /** Stop (or allow again) the automatic send after the window, e.g. to check a photo first. */
    public function hold(PrintOrder $order, bool $hold = true): void
    {
        if ($order->status !== 'paid') {
            throw new RuntimeException(__('Only orders that haven\'t gone to the lab can be held.'));
        }
        $order->update(['held_at' => $hold ? now() : null]);
    }

    /**
     * Send the order to the lab if its window is over and Stripe has released the money. Returns why
     * not otherwise ("window", "held", "funds"), or null when it was sent.
     */
    public function sendIfDue(PrintOrder $order): ?string
    {
        if ($order->status !== 'paid' || $order->parent_id) {
            return 'status';
        }
        if ($order->held_at) {
            return 'held';
        }
        if ($order->cancel_until && $order->cancel_until->isFuture()) {
            return 'window';
        }

        if (! $order->funds_available_at) {
            $order->update(['funds_available_at' => $this->fundsAvailableAt($order)]);
        }
        if ($order->funds_available_at && $order->funds_available_at->isFuture()) {
            return 'funds';
        }

        $this->approve($order);

        return null;
    }

    /**
     * When Stripe releases every payment on this order (the order's own and any add-ons'). If Stripe can't
     * say, don't hold the order forever: treat it as available now.
     */
    protected function fundsAvailableAt(PrintOrder $order): \Illuminate\Support\Carbon
    {
        $latest = now();
        foreach ($this->paymentIntents($order) as $intent) {
            try {
                $at = $this->stripe->fundsAvailableAt($intent);
            } catch (Throwable $e) {
                Log::warning("Print order {$order->number()}: couldn't read Stripe availability: {$e->getMessage()}");
                $at = null;
            }
            if ($at && $at->gt($latest)) {
                $latest = $at;
            }
        }

        return $latest;
    }

    /** @return list<string> the order's Stripe payments, its own first, then merged add-ons. */
    protected function paymentIntents(PrintOrder $order): array
    {
        return collect([$order->stripe_payment_intent])
            ->merge($order->addons()->where('status', 'merged')->pluck('stripe_payment_intent'))
            ->filter()->values()->all();
    }

    /** The client cancels from their order page while the window is open. */
    public function cancelByClient(PrintOrder $order): void
    {
        if ($order->parent_id || ! $order->inCancelWindow()) {
            throw new RuntimeException(__('This order has already gone to the lab and can\'t be cancelled here. Reply to your order email and we\'ll help.'));
        }

        $this->cancel($order, __('Cancelled at your request.'));
    }

    /** Make the print files and create the Prodigi order (run by the queue). */
    public function submit(PrintOrder $order): void
    {
        if ($order->status !== 'approved' || $order->prodigi_order_id) {
            return;
        }

        try {
            $items = [];
            foreach ($order->items()->with('photo')->get() as $item) {
                $this->files->render($item);
                $items[] = [
                    'merchantReference' => (string) $item->id,
                    'sku' => $item->sku,
                    'copies' => $item->copies,
                    'sizing' => 'fillPrintArea',
                    'attributes' => (object) ($item->attributes ?? []),
                    'assets' => [['printArea' => 'default', 'url' => $this->files->url($item)]],
                ];
            }

            $address = $order->shipping_address ?? [];
            $payload = [
                'merchantReference' => $order->number(),
                'shippingMethod' => $order->shipping_method ?: 'Budget',
                'idempotencyKey' => $order->ulid,
                'callbackUrl' => $this->callbackUrl(),
                'recipient' => [
                    'name' => $order->customer_name ?: 'Customer',
                    'email' => $order->customer_email,
                    'phoneNumber' => $order->customer_phone,
                    'address' => [
                        'line1' => $address['line1'] ?? '',
                        'line2' => $address['line2'] ?? null,
                        'postalOrZipCode' => $address['postal_code'] ?? '',
                        'countryCode' => $address['country'] ?? 'US',
                        'townOrCity' => $address['city'] ?? '',
                        'stateOrCounty' => $address['state'] ?? null,
                    ],
                ],
                'items' => $items,
                'metadata' => ['print_order' => $order->ulid],
            ];

            $result = $this->prodigi->createOrder($payload);

            $order->update([
                'status' => 'submitted',
                'submitted_at' => now(),
                'prodigi_order_id' => $result['id'],
                'prodigi_status' => $result['status']['stage'] ?? null,
                'notes' => null,
            ]);
            Log::info("Print order {$order->number()} sent to Prodigi as {$result['id']}");
        } catch (Throwable $e) {
            $order->update(['status' => 'failed', 'notes' => mb_substr($e->getMessage(), 0, 1000)]);
            Log::warning("Print order {$order->number()} could not be sent to the lab: {$e->getMessage()}");
        }
    }

    /** Ask Prodigi where the order is; mark shipped (and email tracking) once it ships. */
    public function refresh(PrintOrder $order): void
    {
        if (! $order->prodigi_order_id || in_array($order->status, ['cancelled'], true)) {
            return;
        }

        $remote = $this->prodigi->order($order->prodigi_order_id);
        $stage = $remote['status']['stage'] ?? null;
        $tracking = collect($remote['shipments'] ?? [])
            ->map(fn ($s) => array_filter([
                'carrier' => trim(($s['carrier']['name'] ?? '').' '.($s['carrier']['service'] ?? '')) ?: null,
                'number' => $s['tracking']['number'] ?? null,
                'url' => $s['tracking']['url'] ?? null,
                'status' => $s['status'] ?? null,
            ]))
            ->filter(fn ($t) => ! empty($t['number']) || ! empty($t['url']))
            ->values()->all();

        $shipped = $stage === 'Complete'
            || (! empty($remote['shipments']) && collect($remote['shipments'])->every(fn ($s) => ($s['status'] ?? null) === 'Shipped'));

        $changes = ['prodigi_status' => $stage, 'status_checked_at' => now()];
        if ($tracking) {
            $changes['tracking'] = $tracking;
        }
        if ($stage === 'Cancelled' && $order->status !== 'cancelled') {
            $changes['status'] = 'failed';
            $changes['notes'] = __('The lab cancelled this order. Check the Prodigi dashboard; the client has not been refunded yet.');
        } elseif ($shipped && $order->status !== 'shipped') {
            $changes['status'] = 'shipped';
            $changes['shipped_at'] = now();
        }
        $order->update($changes);

        if ($order->status === 'shipped' && ! $order->shipped_email_at && $order->customer_email) {
            Notification::route('mail', $order->customer_email)->notify(new PrintOrderShipped($order));
            $order->update(['shipped_email_at' => now()]);
        }
    }

    /**
     * Cancel and refund in full. Orders already at the lab are cancelled there first; once printing has
     * started Prodigi refuses, and so do we.
     */
    public function cancel(PrintOrder $order, ?string $reason = null): void
    {
        if (in_array($order->status, ['pending_payment', 'cancelled', 'shipped', 'merged'], true)) {
            throw new RuntimeException(__('This order can\'t be cancelled.'));
        }

        // Not at the lab yet: take it out of the queue first, so the automatic send can't pick it up mid-refund.
        $previous = $order->status;
        if ($previous === 'paid') {
            if (! PrintOrder::where('id', $order->id)->where('status', 'paid')->update(['status' => 'cancelled'])) {
                throw new RuntimeException(__('This order just went to the lab. Try again from the orders page.'));
            }
        }

        $refunds = [];
        try {
            if ($order->prodigi_order_id && $order->prodigi_status !== 'Cancelled') {
                $this->prodigi->cancelOrder($order->prodigi_order_id); // throws when it's too late
            }

            // Full refund: the order's own payment and every add-on folded into it.
            foreach ($this->paymentIntents($order) as $intent) {
                $refunds[] = $this->stripe->refund($intent);
            }
        } catch (Throwable $e) {
            if ($refunds) {
                // Some payments came back, some didn't: say so, and leave the rest to finish in Stripe.
                $order->update(['status' => 'failed', 'stripe_refund_id' => implode(',', $refunds),
                    'notes' => __('Only partly refunded (:ids). Finish the refund in Stripe: :error', ['ids' => implode(', ', $refunds), 'error' => $e->getMessage()])]);
            } elseif ($previous === 'paid') {
                PrintOrder::where('id', $order->id)->update(['status' => 'paid']);
            }
            throw $e;
        }

        $order->update([
            'status' => 'cancelled',
            'cancelled_at' => now(),
            'refunded_at' => $refunds ? now() : null,
            'stripe_refund_id' => $refunds ? implode(',', $refunds) : null,
            'notes' => $reason,
        ]);
        $order->addons()->where('status', 'merged')->update(['status' => 'cancelled', 'cancelled_at' => now(), 'refunded_at' => $refunds ? now() : null]);
        $refund = $refunds !== [];

        if ($order->customer_email) {
            Notification::route('mail', $order->customer_email)->notify(new PrintOrderCancelled($order, $refund));
        }
    }

    public function callbackToken(): string
    {
        return substr(hash_hmac('sha256', 'prodigi-callback', (string) config('app.key')), 0, 40);
    }

    protected function callbackUrl(): string
    {
        $base = rtrim((string) (config('fork.prints.file_base_url') ?: config('app.url')), '/');

        return $base.route('prints.prodigi.callback', ['token' => $this->callbackToken()], absolute: false);
    }
}
