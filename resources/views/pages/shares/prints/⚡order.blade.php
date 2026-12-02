<?php

use App\Models\Gallery;
use App\Models\PrintOrder;
use App\Services\Prints\PrintCart;
use App\Services\Prints\PrintCheckout;
use App\Services\Prints\PrintFulfillment;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Layout;
use Livewire\Component;

/*
 * Eugene fork print store: order status page (Stripe returns here after payment). While the order is in
 * its window the client can add more prints (same box) or cancel for a full refund.
 */
new #[Layout('layouts.guest', ['fullScreen' => true, 'hideSourceLink' => true])] class extends Component
{
    public Gallery $gallery;

    public PrintOrder $order;

    public ?string $error = null;

    public bool $justAdded = false;

    public function mount(): void
    {
        abort_unless($this->gallery->is_shared && $this->order->gallery_id === $this->gallery->id, 404);

        $sessionId = (string) request()->query('session_id', '');
        if ($this->order->status === 'pending_payment' && $sessionId !== '') {
            if (app(PrintCheckout::class)->confirm($this->order, $sessionId)) {
                app(PrintCart::class)->clear($this->gallery);
                app(PrintCheckout::class)->stopAdding($this->gallery);
            }
            $this->order->refresh();
        }

        // A paid add-on lives inside its order now (even after that order is cancelled): show that one.
        if (in_array($this->order->status, ['merged', 'cancelled'], true) && $this->order->parent) {
            $this->justAdded = $this->order->status === 'merged' && $this->order->parent->status !== 'cancelled';
            $this->order = $this->order->parent;
        }
    }

    public function addMore()
    {
        try {
            app(PrintCheckout::class)->startAdding($this->order);
        } catch (Throwable $e) {
            $this->error = $e->getMessage();

            return;
        }

        return $this->redirect(route('shares.show', ['gallery' => $this->gallery, 'slug' => $this->gallery->slug]));
    }

    public function cancelOrder(): void
    {
        $this->error = null;
        try {
            app(PrintFulfillment::class)->cancelByClient($this->order);
            app(PrintCheckout::class)->stopAdding($this->gallery);
        } catch (Throwable $e) {
            Log::warning("Client cancel of print order {$this->order->number()} failed: {$e->getMessage()}");
            $this->error = $e instanceof RuntimeException ? $e->getMessage() : __('We couldn\'t cancel right now. Please reply to your order email and we\'ll take care of it.');
        }
        $this->order->refresh();
    }

    public function deadline(): string
    {
        return $this->order->cancel_until?->timezone(config('fork.display_timezone'))->format('l, M j \a\t g:i a T') ?? '';
    }

    public function money(int $cents): string
    {
        return '$'.number_format($cents / 100, 2);
    }
}; ?>

<div class="min-h-dvh bg-zinc-950 text-zinc-100">
    <div class="flex h-12 items-center border-b border-white/10 px-3">
        <a href="{{ route('shares.show', ['gallery' => $gallery, 'slug' => $gallery->slug]) }}" class="inline-flex items-center gap-2 rounded-full px-3 py-1.5 text-sm text-zinc-300 hover:bg-white/10 hover:text-white">
            <x-icon name="arrow-left" class="size-5" /> {{ __('Back to gallery') }}
        </a>
    </div>
<div class="mx-auto w-full max-w-2xl px-4 py-8 lg:px-8">
    @if ($order->status === 'cancelled')
        <h1 class="text-2xl font-semibold uppercase tracking-[0.12em]" style="color: var(--color-accent)">{{ __('Order :number cancelled', ['number' => $order->number()]) }}</h1>
        <p class="mt-2 text-zinc-300">
            @if ($order->refunded_at)
                {{ __('You\'ve been refunded :total. It can take 5 to 10 business days to show on your statement.', ['total' => $this->money($order->total_cents)]) }}
            @else
                {{ __('This order was cancelled.') }}
            @endif
        </p>
    @elseif ($order->paid_at)
        <h1 class="text-2xl font-semibold uppercase tracking-[0.12em]" style="color: var(--color-accent)">{{ $justAdded ? __('Added to your order!') : __('Thank you!') }}</h1>
        <p class="mt-2 text-zinc-300">
            @if ($justAdded)
                {{ __('Your new prints are part of order :number now and will ship in the same box.', ['number' => $order->number()]) }}
            @elseif ($order->inCancelWindow())
                {{ __('Your order :number is in. We\'ve emailed you a receipt, and you\'ll get another email when it ships.', ['number' => $order->number()]) }}
            @else
                {{ __('Your order :number is in, and you\'ll get an email when it ships.', ['number' => $order->number()]) }}
            @endif
        </p>
    @elseif ($order->status === 'pending_payment')
        <h1 class="text-2xl font-semibold uppercase tracking-[0.12em]" style="color: var(--color-accent)">{{ __('Order not paid yet') }}</h1>
        <p class="mt-2 text-zinc-300">{{ __('We haven\'t received the payment for this order. If you just paid, refresh this page in a minute.') }}</p>
    @else
        <h1 class="text-2xl font-semibold uppercase tracking-[0.12em]" style="color: var(--color-accent)">{{ __('Order :number', ['number' => $order->number()]) }}</h1>
    @endif

    @if ($order->inCancelWindow())
        <div class="mt-5 rounded-lg border border-white/10 bg-zinc-900 p-4 text-sm" data-cancel-window>
            <p class="font-semibold uppercase tracking-[0.08em]" style="color: var(--color-accent)">{{ __('Forgot something? Changed your mind?') }}</p>
            <p class="mt-1 text-zinc-300">
                {{ __('Until :deadline you can add more prints (they ship in the same box) or cancel for a full refund. After that your order goes to the print lab.', ['deadline' => $this->deadline()]) }}
            </p>
            <div class="mt-3 flex flex-wrap gap-2">
                <button type="button" wire:click="addMore" class="inline-flex items-center gap-1.5 rounded-full bg-(--color-accent) px-4 py-2 text-sm font-semibold text-(--color-accent-foreground)"><x-icon name="plus" class="size-4" /> {{ __('Add more prints') }}</button>
                <button type="button" wire:click="cancelOrder" class="rounded-full border border-zinc-500 px-4 py-2 text-sm text-zinc-200 hover:border-zinc-300"
                    wire:confirm="{{ __('Cancel order :number and get a full refund of :total?', ['number' => $order->number(), 'total' => $this->money($order->total_cents)]) }}">{{ __('Cancel order') }}</button>
            </div>
        </div>
    @endif
    @if ($error)<p class="mt-3 text-sm text-red-400">{{ $error }}</p>@endif

    <p class="mt-4 text-sm"><span class="text-zinc-400">{{ __('Status') }}:</span> {{ __($order->statusLabel()) }}</p>

    <div class="mt-5 divide-y divide-white/10 rounded-lg border border-white/10 bg-zinc-900 text-sm text-zinc-200">
        @foreach ($order->items as $item)
            <div class="flex justify-between gap-4 p-3">
                <span>{{ $item->copies }} × {{ $item->description }}</span>
                <span class="tabular-nums">{{ $this->money($item->unit_price_cents * $item->copies) }}</span>
            </div>
        @endforeach
        <div class="flex justify-between p-3"><span>{{ __('Shipping') }}</span><span class="tabular-nums">{{ $this->money($order->shipping_cents) }}</span></div>
        @if ($order->tax_cents)<div class="flex justify-between p-3"><span>{{ __('Sales tax') }}</span><span class="tabular-nums">{{ $this->money($order->tax_cents) }}</span></div>@endif
        <div class="flex justify-between p-3 text-base font-semibold text-zinc-100"><span>{{ __('Total') }}</span><span class="tabular-nums">{{ $this->money($order->total_cents) }}</span></div>
    </div>

    @foreach ($order->tracking ?? [] as $t)
        @if (! empty($t['url']))
            <p class="mt-4 text-sm">{{ $t['carrier'] ?? __('Tracking') }}: <a class="underline" target="_blank" rel="noopener" href="{{ $t['url'] }}">{{ $t['number'] ?? __('track your package') }}</a></p>
        @endif
    @endforeach

    <a href="{{ route('shares.show', ['gallery' => $gallery, 'slug' => $gallery->slug]) }}" class="mt-6 inline-block text-sm text-zinc-300 underline hover:text-white">{{ __('Back to the gallery') }}</a>
</div>
</div>
