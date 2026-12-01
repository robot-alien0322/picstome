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

    public int $copies = 1;

    public bool $added = false;

    public function mount(): void
    {
        abort_unless($this->gallery->is_shared, 404);
        abort_unless($this->photo->gallery_id === $this->gallery->id && ! $this->photo->isArchived() && $this->photo->isImage(), 404);
        abort_if($this->menu->isEmpty(), 404);

        $this->productId = $this->menu->first()['product']->id;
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

    public function money(int $cents): string
    {
        return '$'.number_format($cents / 100, $cents % 100 ? 2 : 0);
    }

    public function quality(PrintProduct $product): ?string
    {
        return PrintCrop::quality($this->photo, $product);
    }
}; ?>

<div class="mx-auto w-full max-w-6xl px-4 py-6 lg:px-8">
    <div class="mb-5 flex items-center justify-between gap-3">
        <a href="{{ route('shares.photos.show', ['gallery' => $gallery, 'photo' => $photo]) }}" class="text-sm text-zinc-500 hover:text-zinc-900 dark:hover:text-white">
            ← {{ __('Back to photo') }}
        </a>
        <a href="{{ route('shares.prints.cart', ['gallery' => $gallery]) }}" class="rounded-full border border-zinc-300 px-3 py-1 text-sm dark:border-white/20">
            {{ __('Cart') }} ({{ $this->cartCount }})
        </a>
    </div>

    <div class="grid gap-8 lg:grid-cols-[1fr_22rem]">
        {{-- Framing: drag the box to choose what's printed --}}
        <div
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
            class="select-none"
        >
            <div class="relative mx-auto w-fit overflow-hidden rounded">
                <img x-ref="img" src="{{ $photo->large_thumbnail_url }}" alt="{{ $photo->name }}" class="block max-h-[70vh] w-auto rounded" draggable="false" />
                <div
                    class="absolute cursor-move border-2 border-white shadow-[0_0_0_9999px_rgba(0,0,0,0.45)]"
                    :style="`left:${x*100}%;top:${y*100}%;width:${w*100}%;height:${h*100}%`"
                    x-on:mousedown.prevent="start($event)" x-on:touchstart.prevent="start($event)"
                ></div>
            </div>
            <p class="mt-3 text-center text-xs text-zinc-500">
                @if (($this->crop['w'] ?? 1) < 1 || ($this->crop['h'] ?? 1) < 1)
                    {{ __('This size trims the photo a little. Drag the box to choose what gets printed.') }}
                @else
                    {{ __('This size fits the whole photo.') }}
                @endif
            </p>

            {{-- Add to cart (needs the crop position from this Alpine scope) --}}
            <div class="mt-6 flex flex-wrap items-center justify-center gap-3">
                <label class="flex items-center gap-2 text-sm">
                    {{ __('Copies') }}
                    <input type="number" min="1" max="{{ \App\Services\Prints\PrintCart::MAX_COPIES }}" wire:model="copies" class="w-20 rounded-lg border-zinc-300 px-2 py-1 text-sm dark:border-white/10 dark:bg-zinc-900" />
                </label>
                <x-ts-button type="button" variant="primary" class="btn-ink" x-on:click="$wire.add(x, y)" wire:loading.attr="disabled">
                    {{ __('Add to cart') }}
                    @if ($this->product)
                        · {{ $this->money($this->menu->firstWhere('product.id', $productId)['price_cents'] * max(1, (int) $copies)) }}
                    @endif
                </x-ts-button>
            </div>
            @if ($added)
                <p class="mt-3 text-center text-sm text-emerald-700 dark:text-emerald-400">
                    {{ __('Added to your cart.') }}
                    <a class="underline" href="{{ route('shares.prints.cart', ['gallery' => $gallery]) }}">{{ __('View cart') }}</a>
                    · <a class="underline" href="{{ route('shares.photos.show', ['gallery' => $gallery, 'photo' => $photo]) }}">{{ __('Keep browsing') }}</a>
                </p>
            @endif
            @error('copies') <p class="mt-2 text-center text-sm text-red-600">{{ $message }}</p> @enderror
        </div>

        {{-- Product menu --}}
        <div class="space-y-4">
            <div>
                <h1 class="text-lg font-semibold">{{ __('Order prints') }}</h1>
                <p class="text-sm text-zinc-500">{{ $photo->name }}</p>
            </div>
            @foreach ($this->menu->groupBy(fn ($row) => $row['product']->category) as $category => $rows)
                <div>
                    <p class="mb-1.5 text-xs font-medium uppercase tracking-wide text-zinc-500">{{ $rows->first()['product']->categoryLabel() }}</p>
                    <div class="space-y-1.5">
                        @foreach ($rows as $row)
                            @php($p = $row['product'])
                            @php($q = $this->quality($p))
                            <button type="button" wire:key="p-{{ $p->id }}"
                                wire:click="choose({{ $p->id }})"
                                x-on:click="$dispatch('print-crop', @js(\App\Services\Prints\PrintCrop::size($photo, $p)))"
                                @disabled($q === 'low')
                                class="flex w-full items-center justify-between rounded-lg border px-3 py-2 text-left text-sm disabled:cursor-not-allowed disabled:opacity-40 {{ $p->id === $productId ? 'border-zinc-900 ring-1 ring-zinc-900 dark:border-white dark:ring-white' : 'border-zinc-200 dark:border-white/10' }}">
                                <span>
                                    {{ $p->sizeLabel() }}
                                    @if ($q === 'soft')<span class="ml-1 text-xs text-amber-600">{{ __('may look soft') }}</span>@endif
                                    @if ($q === 'low')<span class="ml-1 text-xs text-zinc-500">{{ __('photo too small') }}</span>@endif
                                </span>
                                <span class="tabular-nums">{{ $this->money($row['price_cents']) }}</span>
                            </button>
                        @endforeach
                    </div>
                </div>
            @endforeach
            <p class="text-xs text-zinc-500">{{ __('Printed by a professional lab and shipped to you. Shipping is added at checkout.') }}</p>
        </div>
    </div>
</div>
