<?php

use App\Models\Gallery;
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
new #[Layout('layouts.guest', ['hideSourceLink' => true])] class extends Component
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

    #[Computed]
    public function totals(): ?array
    {
        if ($this->lines->isEmpty()) {
            return null;
        }
        try {
            return app(PrintCheckout::class)->totals($this->lines);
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

<div class="mx-auto w-full max-w-3xl px-4 py-6 lg:px-8">
    <a href="{{ route('shares.show', ['gallery' => $gallery, 'slug' => $gallery->slug]) }}" class="text-sm text-zinc-500 hover:text-zinc-900 dark:hover:text-white">
        ← {{ __('Back to gallery') }}
    </a>
    <h1 class="mt-3 text-xl font-semibold">{{ __('Your prints') }}</h1>

    @if ($this->lines->isEmpty())
        <p class="mt-8 text-zinc-500">{{ __('Your cart is empty. Open a photo and choose "Order prints".') }}</p>
    @else
        <div class="mt-5 divide-y divide-zinc-200 rounded-xl border border-zinc-200 dark:divide-white/10 dark:border-white/10">
            @foreach ($this->lines as $line)
                <div wire:key="line-{{ $line['line'] }}" class="flex items-center gap-4 p-3">
                    <div class="relative size-16 shrink-0 overflow-hidden rounded bg-zinc-100 dark:bg-white/5">
                        <img src="{{ $line['photo']->thumbnail_url }}" alt="" class="absolute max-w-none"
                            style="width: {{ 100 / $line['crop']['w'] }}%; height: {{ 100 / $line['crop']['h'] }}%; left: -{{ $line['crop']['x'] / $line['crop']['w'] * 100 }}%; top: -{{ $line['crop']['y'] / $line['crop']['h'] * 100 }}%; object-fit: fill" />
                    </div>
                    <div class="min-w-0 flex-1 text-sm">
                        <p class="font-medium">{{ $line['product']->sizeLabel() }} {{ $line['product']->name }}@if ($line['options']) <span class="font-normal text-zinc-500">· {{ \App\Models\PrintProduct::describeOptions($line['options']) }}</span>@endif</p>
                        <p class="truncate text-zinc-500">{{ $line['photo']->name }} · {{ $this->money($line['unit_cents']) }} {{ __('each') }}</p>
                    </div>
                    <input type="number" min="1" max="{{ \App\Services\Prints\PrintCart::MAX_COPIES }}" value="{{ $line['copies'] }}"
                        x-on:change="$wire.setCopies(@js($line['line']), parseInt($event.target.value) || 1)"
                        class="w-16 rounded-lg border-zinc-300 px-2 py-1 text-sm dark:border-white/10 dark:bg-zinc-900" aria-label="{{ __('Copies') }}" />
                    <span class="w-20 text-right text-sm tabular-nums">{{ $this->money($line['total_cents']) }}</span>
                    <button type="button" wire:click="remove(@js($line['line']))" class="text-xs text-zinc-500 hover:text-red-600">{{ __('Remove') }}</button>
                </div>
            @endforeach
        </div>

        <div class="mt-5 ml-auto w-full max-w-xs space-y-1 text-sm">
            @if ($this->totals)
                <div class="flex justify-between"><span>{{ __('Prints') }}</span><span class="tabular-nums">{{ $this->money($this->totals['items_cents']) }}</span></div>
                <div class="flex justify-between"><span>{{ __('Shipping (US)') }}</span><span class="tabular-nums">{{ $this->money($this->totals['shipping_cents']) }}</span></div>
                <div class="flex justify-between border-t border-zinc-200 pt-1 font-semibold dark:border-white/10"><span>{{ __('Total') }}</span><span class="tabular-nums">{{ $this->money($this->totals['total_cents']) }}</span></div>
                <p class="pt-1 text-xs text-zinc-500">{{ __('Sales tax, if any, is shown at checkout.') }}</p>
                <div class="pt-3">
                    <x-ts-button type="button" variant="primary" class="btn-ink w-full" wire:click="checkout" wire:loading.attr="disabled">{{ __('Checkout') }}</x-ts-button>
                </div>
            @else
                <p class="text-amber-700">{{ __('We couldn\'t get a shipping price right now. Please try again in a few minutes.') }}</p>
            @endif
            @if ($error)<p class="pt-2 text-red-600">{{ $error }}</p>@endif
        </div>
    @endif
</div>
