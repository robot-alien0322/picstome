{{-- Eugene fork print store: floating cart link (or a "prints available" hint) on shared galleries with prints on --}}
@props(['gallery'])
@if ($gallery->prints_enabled && \Illuminate\Support\Facades\Route::has('shares.prints.cart'))
    @php($count = app(\App\Services\Prints\PrintCart::class)->count($gallery))
    @if ($count > 0)
        <a href="{{ route('shares.prints.cart', ['gallery' => $gallery]) }}"
            class="fixed bottom-5 right-5 z-40 inline-flex items-center gap-2 rounded-full bg-zinc-900 px-5 py-3 text-sm font-semibold text-white shadow-lg dark:bg-white dark:text-zinc-900"
            data-print-cart-pill>
            <x-icon name="shopping-cart" class="size-5" />
            {{ trans_choice(':count print in cart|:count prints in cart', $count, ['count' => $count]) }} · {{ __('Checkout') }} →
        </a>
    @else
        <div x-data="{ open: true }" x-show="open"
            class="fixed bottom-5 right-5 z-40 flex max-w-xs items-start gap-3 rounded-2xl bg-white px-4 py-3 text-sm shadow-lg ring-1 ring-zinc-200 dark:bg-zinc-900 dark:ring-white/10"
            data-print-hint>
            <x-icon name="shopping-cart" class="mt-0.5 size-5 shrink-0" />
            <span>{{ __('Prints available! Open any photo and tap the cart button to order.') }}</span>
            <button type="button" class="text-zinc-400 hover:text-zinc-700" x-on:click="open = false" aria-label="{{ __('Close') }}">✕</button>
        </div>
    @endif
@endif
