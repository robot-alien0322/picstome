<?php

use App\Models\Gallery;
use App\Models\Photo;
use App\Models\PrintProduct;
use App\Services\Prints\PrintCart;
use App\Services\Prints\PrintCrop;
use App\Services\Prints\PrintPricing;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;

/*
 * Eugene fork print store: pick a print for one photo, frame it, add to cart.
 */
new #[Layout('layouts.guest', ['hideSourceLink' => true])] class extends Component
{
    public Gallery $gallery;

    public Photo $photo;

    public ?int $productId = null;

    public ?string $category = null;

    public int $copies = 1;

    public bool $added = false;

    public function mount(): void
    {
        abort_unless($this->gallery->is_shared, 404);
        abort_unless($this->photo->gallery_id === $this->gallery->id && ! $this->photo->isArchived() && $this->photo->isImage(), 404);
        abort_if($this->menu->isEmpty(), 404);

        // Start on an 8x10 photo print when offered (the size most people order), else the first item.
        $start = $this->menu->first(fn ($row) => $row['product']->category === 'print' && $row['product']->sizeLabel() === '8x10')
            ?? $this->menu->first();
        $this->productId = $start['product']->id;
        $this->category = $start['product']->category;
    }

    #[Computed]
    public function menu(): Collection
    {
        return app(PrintPricing::class)->menu($this->gallery);
    }

    #[Computed]
    public function product(): ?PrintProduct
    {
        return $this->menu->firstWhere('product.id', $this->productId)['product'] ?? null;
    }

    #[Computed]
    public function crop(): ?array
    {
        return $this->product ? PrintCrop::size($this->photo, $this->product) : null;
    }

    #[Computed]
    public function cartCount(): int
    {
        return app(PrintCart::class)->count($this->gallery);
    }

    public function chooseCategory(string $category): void
    {
        $first = $this->menu->first(fn ($row) => $row['product']->category === $category && $this->quality($row['product']) !== 'low')
            ?? $this->menu->first(fn ($row) => $row['product']->category === $category);
        if ($first) {
            $this->category = $category;
            $this->choose($first['product']->id);
            $this->dispatch('print-crop', ...PrintCrop::size($this->photo, $first['product']));
        }
    }

    public function choose(int $productId): void
    {
        if ($this->menu->firstWhere('product.id', $productId)) {
            $this->productId = $productId;
            $this->added = false;
            unset($this->product, $this->crop);
        }
    }

    public function add(float $x, float $y): void
    {
        $product = $this->product;
        abort_unless($product, 422);

        $this->validate(['copies' => 'required|integer|min:1|max:'.PrintCart::MAX_COPIES]);

        app(PrintCart::class)->add($this->gallery, $this->photo, $product, $this->copies, PrintCrop::make($this->photo, $product, $x, $y));
        $this->added = true;
        unset($this->cartCount);
    }

    #[Computed]
    public function price(): ?int
    {
        return $this->menu->firstWhere('product.id', $this->productId)['price_cents'] ?? null;
    }

    public function money(int $cents): string
    {
        return '$'.number_format($cents / 100, $cents % 100 ? 2 : 0);
    }

    public function quality(PrintProduct $product): ?string
    {
        return PrintCrop::quality($this->photo, $product);
    }
}; ?>

<div class="mx-auto w-full max-w-6xl px-4 py-6 lg:px-8"
    x-data="{
        w: @js($this->crop['w'] ?? 1), h: @js($this->crop['h'] ?? 1),
        x: 0, y: 0, dragging: false, sx: 0, sy: 0, ox: 0, oy: 0,
        center() { this.x = (1 - this.w) / 2; this.y = (1 - this.h) / 2 },
        start(e) { this.dragging = true; const p = e.touches ? e.touches[0] : e; this.sx = p.clientX; this.sy = p.clientY; this.ox = this.x; this.oy = this.y },
        move(e) {
            if (! this.dragging) return;
            const p = e.touches ? e.touches[0] : e, r = this.$refs.img.getBoundingClientRect();
            this.x = Math.min(Math.max(this.ox + (p.clientX - this.sx) / r.width, 0), 1 - this.w);
            this.y = Math.min(Math.max(this.oy + (p.clientY - this.sy) / r.height, 0), 1 - this.h);
        },
    }"
    x-init="center()"
    x-on:print-crop.window="w = $event.detail.w; h = $event.detail.h; center()"
    x-on:mouseup.window="dragging = false" x-on:touchend.window="dragging = false"
    x-on:mousemove.window="move($event)" x-on:touchmove.window="move($event)"
>
    <div class="mb-5 flex items-center justify-between gap-3">
        <a href="{{ route('shares.photos.show', ['gallery' => $gallery, 'photo' => $photo]) }}" class="text-sm text-zinc-500 hover:text-zinc-900 dark:hover:text-white">
            ← {{ __('Back to photo') }}
        </a>
        <a href="{{ route('shares.prints.cart', ['gallery' => $gallery]) }}"
            class="inline-flex items-center gap-2 rounded-full border px-4 py-1.5 text-sm font-medium {{ $this->cartCount ? 'border-zinc-900 bg-zinc-900 text-white dark:border-white dark:bg-white dark:text-zinc-900' : 'border-zinc-300 dark:border-white/20' }}">
            {{ __('Cart') }} · {{ $this->cartCount }}
        </a>
    </div>

    <div class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_24rem] lg:items-start lg:gap-10">
        {{-- The photo, with the print area marked --}}
        <div class="select-none lg:sticky lg:top-6">
            <div class="relative mx-auto w-fit overflow-hidden rounded-lg">
                <img x-ref="img" src="{{ $photo->large_thumbnail_url }}" alt="{{ $photo->name }}" style="display:block;max-height:68vh;width:auto;max-width:100%" draggable="false" />
                <div
                    style="position:absolute;border:2px solid #fff;box-shadow:0 0 0 9999px rgba(0,0,0,.5);cursor:move;touch-action:none"
                    :style="`position:absolute;border:2px solid #fff;box-shadow:0 0 0 9999px rgba(0,0,0,.5);cursor:move;touch-action:none;left:${x*100}%;top:${y*100}%;width:${w*100}%;height:${h*100}%`"
                    x-on:mousedown.prevent="start($event)" x-on:touchstart.prevent="start($event)"
                ></div>
            </div>
            <p class="mt-3 text-center text-sm text-zinc-500">
                @if (($this->crop['w'] ?? 1) < 0.999 || ($this->crop['h'] ?? 1) < 0.999)
                    {{ __('The bright area is what gets printed. Drag it to adjust.') }}
                @else
                    {{ __('The whole photo fits this size.') }}
                @endif
            </p>
        </div>

        {{-- Steps: type, size, copies, add --}}
        <div class="space-y-6 rounded-2xl border border-zinc-200 p-5 dark:border-white/10">
            <div>
                <h1 class="text-xl font-semibold">{{ __('Order a print') }}</h1>
                <p class="text-sm text-zinc-500">{{ $photo->name }}</p>
            </div>

            @php($groups = $this->menu->groupBy(fn ($row) => $row['product']->category))

            <div>
                <p class="mb-2 text-sm font-medium">1. {{ __('Choose a type') }}</p>
                <div class="flex flex-wrap gap-2">
                    @foreach ($groups as $cat => $rows)
                        <button type="button" wire:key="cat-{{ $cat }}" wire:click="chooseCategory('{{ $cat }}')"
                            class="rounded-full border px-4 py-2 text-sm font-medium text-zinc-600 dark:text-zinc-300 {{ $cat === $category ? 'border-zinc-900 ring-2 ring-zinc-900 dark:border-white dark:ring-white' : 'border-zinc-300 hover:border-zinc-500 dark:border-white/20' }}">
                            {{ $rows->first()['product']->categoryLabel() }}
                            <span class="font-normal">{{ __('from') }} {{ $this->money($rows->min('price_cents')) }}</span>
                        </button>
                    @endforeach
                </div>
            </div>

            <div>
                <p class="mb-2 text-sm font-medium">2. {{ __('Choose a size') }} <span class="font-normal text-zinc-500">({{ __('inches') }})</span></p>
                <div style="display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:.5rem">
                    @foreach ($groups->get($category, collect()) as $row)
                        @php($p = $row['product'])
                        @php($q = $this->quality($p))
                        <button type="button" wire:key="p-{{ $p->id }}"
                            wire:click="choose({{ $p->id }})"
                            x-on:click="$dispatch('print-crop', @js(\App\Services\Prints\PrintCrop::size($photo, $p)))"
                            @disabled($q === 'low')
                            class="rounded-xl border px-2 py-3 text-center disabled:cursor-not-allowed disabled:opacity-40 {{ $p->id === $productId ? 'border-zinc-900 ring-2 ring-zinc-900 dark:border-white dark:ring-white' : 'border-zinc-300 hover:border-zinc-500 dark:border-white/20' }}">
                            <span class="block text-base font-medium text-zinc-600 dark:text-zinc-300">{{ $p->sizeLabel() }}</span>
                            <span class="block text-sm tabular-nums text-zinc-600 dark:text-zinc-300">{{ $this->money($row['price_cents']) }}</span>
                            @if ($q === 'soft')<span class="block text-[11px] text-amber-600">{{ __('may look soft') }}</span>@endif
                            @if ($q === 'low')<span class="block text-[11px] text-zinc-500">{{ __('photo too small') }}</span>@endif
                        </button>
                    @endforeach
                </div>
                @if ($this->product)
                    <p class="mt-2 text-xs text-zinc-500">{{ $this->product->name }}</p>
                @endif
            </div>

            <div>
                <p class="mb-2 text-sm font-medium">3. {{ __('How many?') }}</p>
                <div class="inline-flex items-center rounded-full border border-zinc-300 dark:border-white/20">
                    <button type="button" class="px-4 py-2 text-lg leading-none" wire:click="$set('copies', {{ max(1, $copies - 1) }})" aria-label="{{ __('Fewer') }}">−</button>
                    <span class="min-w-8 text-center tabular-nums">{{ $copies }}</span>
                    <button type="button" class="px-4 py-2 text-lg leading-none" wire:click="$set('copies', {{ min(\App\Services\Prints\PrintCart::MAX_COPIES, $copies + 1) }})" aria-label="{{ __('More') }}">+</button>
                </div>
                @error('copies') <p class="mt-2 text-sm text-red-600">{{ $message }}</p> @enderror
            </div>

            @if ($added)
                <div class="space-y-3 rounded-xl bg-emerald-50 p-4 text-sm text-emerald-900 dark:bg-emerald-500/10 dark:text-emerald-200">
                    <p class="font-medium">✓ {{ __('Added to your cart.') }}</p>
                    <div class="flex flex-wrap gap-2">
                        <a href="{{ route('shares.prints.cart', ['gallery' => $gallery]) }}" class="rounded-full bg-zinc-900 px-4 py-2 font-medium text-white dark:bg-white dark:text-zinc-900">{{ __('Go to cart & checkout') }}</a>
                        <a href="{{ route('shares.show', ['gallery' => $gallery, 'slug' => $gallery->slug]) }}" class="rounded-full border border-zinc-300 px-4 py-2 dark:border-white/20">{{ __('Keep browsing') }}</a>
                    </div>
                    <button type="button" class="text-xs underline" wire:click="$set('added', false)">{{ __('Add another size of this photo') }}</button>
                </div>
            @else
                <button type="button" x-on:click="$wire.add(x, y)" wire:loading.attr="disabled"
                    class="w-full rounded-full bg-zinc-900 px-5 py-3 text-base font-semibold text-white disabled:opacity-60 dark:bg-white dark:text-zinc-900">
                    {{ __('Add to cart') }}
                    @if ($this->price !== null)
                        · {{ $this->money($this->price * max(1, (int) $copies)) }}
                    @endif
                </button>
            @endif

            <p class="text-xs text-zinc-500">{{ __('Printed by a professional lab and shipped to your door. Shipping is added at checkout.') }}</p>
        </div>
    </div>
</div>
