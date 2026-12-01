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
 * After payment (Eugene fork print store): the photographer approves, the files are made and the order
 * goes to Prodigi; status and tracking come back by callback (and an hourly check); cancel = refund.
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
        if (! in_array($order->status, ['paid', 'failed'], true)) {
            throw new RuntimeException(__('Only paid orders can be approved.'));
        }

        $order->update(['status' => 'approved', 'approved_at' => $order->approved_at ?? now(), 'notes' => null]);
        SubmitPrintOrder::dispatch($order->id);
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
        if (in_array($order->status, ['pending_payment', 'cancelled', 'shipped'], true)) {
            throw new RuntimeException(__('This order can\'t be cancelled.'));
        }

        if ($order->prodigi_order_id && $order->prodigi_status !== 'Cancelled') {
            $this->prodigi->cancelOrder($order->prodigi_order_id); // throws when it's too late
        }

        $refund = null;
        if ($order->stripe_payment_intent) {
            $refund = $this->stripe->refund($order->stripe_payment_intent);
        }

        $order->update([
            'status' => 'cancelled',
            'cancelled_at' => now(),
            'refunded_at' => $refund ? now() : null,
            'stripe_refund_id' => $refund,
            'notes' => $reason,
        ]);

        if ($order->customer_email) {
            Notification::route('mail', $order->customer_email)->notify(new PrintOrderCancelled($order, (bool) $refund));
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
