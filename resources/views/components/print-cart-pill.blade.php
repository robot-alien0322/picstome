{{-- Eugene fork print store: floating cart link on shared galleries with prints on --}}
@props(['gallery'])
@if ($gallery->prints_enabled && \Illuminate\Support\Facades\Route::has('shares.prints.cart'))
    @php($count = app(\App\Services\Prints\PrintCart::class)->count($gallery))
    @if ($count > 0)
        <a href="{{ route('shares.prints.cart', ['gallery' => $gallery]) }}"
            class="fixed bottom-5 right-5 z-40 rounded-full bg-zinc-900 px-4 py-2 text-sm font-medium text-white shadow-lg dark:bg-white dark:text-zinc-900"
            data-print-cart-pill>
            {{ trans_choice(':count print in cart|:count prints in cart', $count, ['count' => $count]) }} →
        </a>
    @endif
@endif
