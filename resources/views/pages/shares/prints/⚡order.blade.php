<?php

use App\Models\Gallery;
use App\Models\PrintOrder;
use App\Services\Prints\PrintCart;
use App\Services\Prints\PrintCheckout;
use Livewire\Attributes\Layout;
use Livewire\Component;

/*
 * Eugene fork print store: order status page (Stripe returns here after payment).
 */
new #[Layout('layouts.guest', ['hideSourceLink' => true])] class extends Component
{
    public Gallery $gallery;

    public PrintOrder $order;

    public function mount(): void
    {
        abort_unless($this->gallery->is_shared && $this->order->gallery_id === $this->gallery->id, 404);

        $sessionId = (string) request()->query('session_id', '');
        if ($this->order->status === 'pending_payment' && $sessionId !== '') {
            if (app(PrintCheckout::class)->confirm($this->order, $sessionId)) {
                app(PrintCart::class)->clear($this->gallery);
            }
            $this->order->refresh();
        }
    }

    public function money(int $cents): string
    {
        return '$'.number_format($cents / 100, 2);
    }
}; ?>

<div class="mx-auto w-full max-w-2xl px-4 py-10 lg:px-8">
    @if ($order->paid_at)
        <h1 class="text-2xl font-semibold">{{ __('Thank you!') }}</h1>
        <p class="mt-2 text-zinc-600 dark:text-zinc-300">
            {{ __('Your order :number is in. Your photographer checks every order before it goes to the lab, and you\'ll get an email when it ships.', ['number' => $order->number()]) }}
        </p>
    @elseif ($order->status === 'pending_payment')
        <h1 class="text-2xl font-semibold">{{ __('Order not paid yet') }}</h1>
        <p class="mt-2 text-zinc-600 dark:text-zinc-300">{{ __('We haven\'t received the payment for this order. If you just paid, refresh this page in a minute.') }}</p>
    @else
        <h1 class="text-2xl font-semibold">{{ __('Order :number', ['number' => $order->number()]) }}</h1>
    @endif

    <p class="mt-4 text-sm"><span class="text-zinc-500">{{ __('Status') }}:</span> {{ __($order->statusLabel()) }}</p>

    <div class="mt-5 divide-y divide-zinc-200 rounded-xl border border-zinc-200 text-sm dark:divide-white/10 dark:border-white/10">
        @foreach ($order->items as $item)
            <div class="flex justify-between gap-4 p-3">
                <span>{{ $item->copies }} × {{ $item->description }}</span>
                <span class="tabular-nums">{{ $this->money($item->unit_price_cents * $item->copies) }}</span>
            </div>
        @endforeach
        <div class="flex justify-between p-3"><span>{{ __('Shipping') }}</span><span class="tabular-nums">{{ $this->money($order->shipping_cents) }}</span></div>
        @if ($order->tax_cents)<div class="flex justify-between p-3"><span>{{ __('Sales tax') }}</span><span class="tabular-nums">{{ $this->money($order->tax_cents) }}</span></div>@endif
        <div class="flex justify-between p-3 font-semibold"><span>{{ __('Total') }}</span><span class="tabular-nums">{{ $this->money($order->total_cents) }}</span></div>
    </div>

    <a href="{{ route('shares.show', ['gallery' => $gallery, 'slug' => $gallery->slug]) }}" class="mt-6 inline-block text-sm underline">{{ __('Back to the gallery') }}</a>
</div>
