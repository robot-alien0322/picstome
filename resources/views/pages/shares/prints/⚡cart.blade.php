<?php

use App\Models\Gallery;
use App\Models\PrintOrder;
use App\Services\Prints\PrintCart;
use App\Services\Prints\PrintCheckout;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;

/*
 * Eugene fork print store: the visitor's cart for one gallery, then Stripe Checkout.
 */
new #[Layout('layouts.guest', ['fullScreen' => true, 'hideSourceLink' => true])] class extends Component
{
    public Gallery $gallery;

    public ?string $error = null;

    public function mount(): void
    {
        abort_unless($this->gallery->is_shared && $this->gallery->prints_enabled, 404);
    }

    #[Computed]
    public function lines(): Collection
    {
        return app(PrintCart::class)->lines($this->gallery);
    }

    /** The paid order these prints are being added to (client tapped "Add more prints"). */
    #[Computed]
    public function addTo(): ?PrintOrder
    {
        return app(PrintCheckout::class)->addTarget($this->gallery);
    }

    public function newOrder(): void
    {
        app(PrintCheckout::class)->stopAdding($this->gallery);
        unset($this->addTo, $this->totals);
    }

    #[Computed]
    public function totals(): ?array
    {
        if ($this->lines->isEmpty()) {
            return null;
        }
        try {
            return app(PrintCheckout::class)->totals($this->lines, $this->addTo);
        } catch (Throwable $e) {
            Log::warning("Print cart quote failed for gallery #{$this->gallery->id}: {$e->getMessage()}");

            return null;
        }
    }

    public function setCopies(string $line, int $copies): void
    {
        app(PrintCart::class)->setCopies($this->gallery, $line, $copies);
        unset($this->lines, $this->totals);
    }

    public function remove(string $line): void
    {
        app(PrintCart::class)->remove($this->gallery, $line);
        unset($this->lines, $this->totals);
    }

    public function checkout()
    {
        $this->error = null;
        try {
            return $this->redirect(app(PrintCheckout::class)->start($this->gallery));
        } catch (Throwable $e) {
            Log::warning("Print checkout failed for gallery #{$this->gallery->id}: {$e->getMessage()}");
            $this->error = __('Checkout is not available right now. Please try again in a few minutes.');
        }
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

    <div class="mx-auto w-full max-w-3xl px-4 py-8 lg:px-8">
        <h1 class="text-2xl font-semibold uppercase tracking-[0.12em]" style="color: var(--color-accent)">{{ __('Your prints') }}</h1>

        @if ($this->addTo)
            <div class="mt-4 rounded-lg border border-white/10 bg-zinc-900 p-4 text-sm text-zinc-300" data-adding-to>
                {{ __('Adding to order :number. These ship in the same box to :city, so you only pay extra shipping if the box gets bigger.', ['number' => $this->addTo->number(), 'city' => $this->addTo->shipping_address['city'] ?? __('the same address')]) }}
                <button type="button" wire:click="newOrder" class="ml-1 underline hover:text-white">{{ __('Make it a separate order') }}</button>
            </div>
        @endif

        @if ($this->lines->isEmpty())
            <p class="mt-8 text-zinc-400">{{ __('Your cart is empty. Tap the cart button on any photo to order prints.') }}</p>
        @else
            <div class="mt-6 divide-y divide-white/10 rounded-lg border border-white/10 bg-zinc-900">
                @foreach ($this->lines as $line)
                    <div wire:key="line-{{ $line['line'] }}" class="flex items-center gap-4 p-3">
                        <div class="relative size-16 shrink-0 overflow-hidden rounded bg-white/5">
                            <img src="{{ $line['photo']->thumbnail_url }}" alt="" class="absolute max-w-none"
                                style="width: {{ 100 / $line['crop']['w'] }}%; height: {{ 100 / $line['crop']['h'] }}%; left: -{{ $line['crop']['x'] / $line['crop']['w'] * 100 }}%; top: -{{ $line['crop']['y'] / $line['crop']['h'] * 100 }}%; object-fit: fill" />
                        </div>
                        <div class="min-w-0 flex-1 text-sm">
                            <p class="font-medium text-zinc-100">{{ $line['product']->sizeLabel() }} {{ $line['product']->name }}@if ($line['options']) <span class="font-normal text-zinc-400">· {{ \App\Models\PrintProduct::describeOptions($line['options']) }}</span>@endif</p>
                            <p class="truncate text-zinc-400">{{ $line['photo']->name }} · {{ $this->money($line['unit_cents']) }} {{ __('each') }}</p>
                        </div>
                        <input type="number" min="1" max="{{ \App\Services\Prints\PrintCart::MAX_COPIES }}" value="{{ $line['copies'] }}"
                            x-on:change="$wire.setCopies(@js($line['line']), parseInt($event.target.value) || 1)"
                            class="w-16 rounded border border-zinc-600 bg-zinc-950 px-2 py-1 text-sm text-zinc-100" aria-label="{{ __('Copies') }}" />
                        <span class="w-20 text-right text-sm tabular-nums text-zinc-200">{{ $this->money($line['total_cents']) }}</span>
                        <button type="button" wire:click="remove(@js($line['line']))" class="text-xs text-zinc-400 hover:text-red-400">{{ __('Remove') }}</button>
                    </div>
                @endforeach
            </div>

            <div class="mt-6 ml-auto w-full max-w-xs space-y-1 text-sm text-zinc-300">
                @if ($this->totals)
                    <div class="flex justify-between"><span>{{ __('Prints') }}</span><span class="tabular-nums">{{ $this->money($this->totals['items_cents']) }}</span></div>
                    <div class="flex justify-between"><span>{{ $this->addTo ? __('Extra shipping') : __('Shipping (US)') }}</span><span class="tabular-nums">{{ $this->money($this->totals['shipping_cents']) }}</span></div>
                    <div class="flex justify-between border-t border-white/10 pt-2 text-base font-semibold text-zinc-100"><span>{{ __('Total') }}</span><span class="tabular-nums">{{ $this->money($this->totals['total_cents']) }}</span></div>
                    <p class="pt-1 text-xs text-zinc-500">{{ __('Sales tax, if any, is shown at checkout.') }}</p>
                    <div class="pt-4">
                        <button type="button" wire:click="checkout" wire:loading.attr="disabled"
                            class="w-full rounded-full bg-(--color-accent) px-5 py-3 text-base font-semibold text-(--color-accent-foreground) disabled:opacity-60">
                            {{ $this->addTo ? __('Pay & add to order :number', ['number' => $this->addTo->number()]) : __('Checkout') }}
                        </button>
                    </div>
                @else
                    <p class="text-amber-400">{{ __('We couldn\'t get a shipping price right now. Please try again in a few minutes.') }}</p>
                @endif
                @if ($error)<p class="pt-2 text-red-400">{{ $error }}</p>@endif
            </div>
        @endif
    </div>
</div>
