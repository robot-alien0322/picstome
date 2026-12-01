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
use Livewire\Attributes\Url;
use Livewire\Component;

/*
 * Eugene fork print store: buy a print of one photo. The photo stays big on the left; a side panel
 * walks through product (with a mockup of the photo), size, crop and quantity.
 */
new #[Layout('layouts.guest', ['fullScreen' => true, 'hideSourceLink' => true])] class extends Component
{
    public Gallery $gallery;

    public Photo $photo;

    #[Url]
    public ?string $category = null;

    public ?int $productId = null;

    public int $copies = 1;

    /** @var array<string, string> client options, e.g. ['color' => 'black'] */
    public array $options = [];

    public bool $added = false;

    public function mount(): void
    {
        abort_unless($this->gallery->is_shared, 404);
        abort_unless($this->photo->gallery_id === $this->gallery->id && ! $this->photo->isArchived() && $this->photo->isImage(), 404);
        abort_if($this->menu->isEmpty(), 404);

        if ($this->category) {
            $this->chooseCategory($this->category);
        }
    }

    #[Computed]
    public function menu(): Collection
    {
        return app(PrintPricing::class)->menu($this->gallery);
    }

    #[Computed]
    public function groups(): Collection
    {
        return $this->menu->groupBy(fn ($row) => $row['product']->category);
    }

    #[Computed]
    public function product(): ?PrintProduct
    {
        return $this->menu->firstWhere('product.id', $this->productId)['product'] ?? null;
    }

    #[Computed]
    public function crop(): array
    {
        return $this->product ? PrintCrop::size($this->photo, $this->product) : ['w' => 1.0, 'h' => 1.0];
    }

    #[Computed]
    public function price(): ?int
    {
        return $this->menu->firstWhere('product.id', $this->productId)['price_cents'] ?? null;
    }

    #[Computed]
    public function cartCount(): int
    {
        return app(PrintCart::class)->count($this->gallery);
    }

    public function chooseCategory(string $category): void
    {
        $rows = $this->groups->get($category);
        if (! $rows) {
            $this->category = null;

            return;
        }

        // Start on 8x10 when offered (what most people order), else the first size the photo can carry.
        $start = $rows->first(fn ($row) => $row['product']->sizeLabel() === '8x10' && $this->quality($row['product']) !== 'low')
            ?? $rows->first(fn ($row) => $this->quality($row['product']) !== 'low')
            ?? $rows->first();

        $this->category = $category;
        $this->copies = 1;
        $this->choose($start['product']->id);
    }

    public function back(): void
    {
        $this->category = null;
        $this->productId = null;
        $this->added = false;
        unset($this->product, $this->crop, $this->price);
    }

    public function choose(int $productId): void
    {
        $row = $this->menu->firstWhere('product.id', $productId);
        if ($row && $this->quality($row['product']) !== 'low') {
            $this->productId = $productId;
            $this->options = $row['product']->resolveOptions($this->options);
            $this->added = false;
            unset($this->product, $this->crop, $this->price);
            $this->dispatch('print-crop', ...PrintCrop::size($this->photo, $row['product']));
        }
    }

    public function add(float $x, float $y): void
    {
        $product = $this->product;
        abort_unless($product, 422);

        $this->validate(['copies' => 'required|integer|min:1|max:'.PrintCart::MAX_COPIES]);

        app(PrintCart::class)->add($this->gallery, $this->photo, $product, $this->copies, PrintCrop::make($this->photo, $product, $x, $y), $this->options);
        $this->added = true;
        unset($this->cartCount);
    }

    public function setOption(string $key, string $value): void
    {
        if ($this->product && in_array($value, $this->product->options[$key] ?? [], true)) {
            $this->options[$key] = $value;
            $this->added = false;
        }
    }

    public function money(int $cents): string
    {
        return '$'.number_format($cents / 100, 2);
    }

    public function quality(PrintProduct $product): ?string
    {
        return PrintCrop::quality($this->photo, $product);
    }

    /** Short pitch + longer description per product type. */
    public function blurb(string $category): array
    {
        return match ($category) {
            'print' => [
                __('Professional photos deserve professional prints. Printed by a pro lab on real photo paper, perfect for frames, albums and gifts.'),
                __('Lustre photo paper sits halfway between glossy and matte: accurate color, lifelike skin tones and sharp detail, with a fine pebble texture that resists glare and fingerprints. Printed on: 240gsm lustre photographic (C-type) paper.'),
            ],
            'fine_art' => [
                __('Museum-quality prints on cotton rag paper, for the photos you want to frame and keep.'),
                __('Hahnemühle Photo Rag is a 100% cotton, acid-free fine art paper with a smooth matte surface, deep blacks and a soft, velvety feel. Archival: made to last for generations. Printed on: Hahnemühle Photo Rag, 308gsm.'),
            ],
            'framed' => [
                __('Your photo, printed and framed, ready to hang. The print fills the frame edge to edge.'),
                __('A classic wooden frame with a clear acrylic front and a fine art print (Enhanced Matte Art, 200gsm) that fills the frame. Arrives ready to hang. Choose black, white or natural wood.'),
            ],
            'framed_mat' => [
                __('Printed, matted and framed: the classic gallery look, ready to hang.'),
                __('A classic wooden frame with a clear acrylic front and a snow white mat around the photo. The mat shows a slightly smaller window than the frame size, so the photo is cropped to fit it. Fine art print (Enhanced Matte Art, 200gsm). Choose black, white or natural wood.'),
            ],
            'canvas' => [
                __('Gallery-wrapped canvas, stretched and ready to hang. No frame needed.'),
                __('Printed on 400gsm canvas and stretched over a 1.5" (38mm) wooden bar. The edges of the photo are mirrored around the sides, so nothing important wraps out of view. Arrives ready to hang.'),
            ],
            'metal' => [
                __('Vivid, glossy prints on aluminum that seem to float off the wall.'),
                __('ChromaLuxe aluminum prints have brilliant color and depth, and they are waterproof and scratch resistant. A float-mount hanger on the back holds the print slightly off the wall. Finish: high gloss.'),
            ],
            default => ['', ''],
        };
    }
}; ?>

@php
    $photoUrl = $photo->large_thumbnail_url;
    $photoAspect = $photo->width && $photo->height ? $photo->width / $photo->height : 1.5;
    $mockStyle = fn (array $c) => 'aspect-ratio:'.round(($c['w'] * $photoAspect) / max($c['h'], 0.0001), 4)
        .';background-image:url('.e($photoUrl).');background-repeat:no-repeat;background-size:'
        .round(100 / $c['w'], 3).'% '.round(100 / $c['h'], 3).'%;background-position:50% 50%';
@endphp

<div class="flex min-h-dvh flex-col bg-zinc-950 text-zinc-100 lg:h-dvh lg:flex-row lg:overflow-hidden"
    x-data="{
        w: @js($this->crop['w']), h: @js($this->crop['h']),
        x: 0, y: 0, editing: false, dragging: false, sx: 0, sy: 0, ox: 0, oy: 0,
        center() { this.x = (1 - this.w) / 2; this.y = (1 - this.h) / 2 },
        pos() {
            const px = this.w < 1 ? this.x / (1 - this.w) * 100 : 50, py = this.h < 1 ? this.y / (1 - this.h) * 100 : 50;
            return `${px}% ${py}%`;
        },
        start(e) { this.dragging = true; const p = e.touches ? e.touches[0] : e; this.sx = p.clientX; this.sy = p.clientY; this.ox = this.x; this.oy = this.y },
        move(e) {
            if (! this.dragging) return;
            const p = e.touches ? e.touches[0] : e, r = this.$refs.cropimg.getBoundingClientRect();
            this.x = Math.min(Math.max(this.ox + (p.clientX - this.sx) / r.width, 0), 1 - this.w);
            this.y = Math.min(Math.max(this.oy + (p.clientY - this.sy) / r.height, 0), 1 - this.h);
        },
    }"
    x-init="center()"
    x-on:print-crop.window="w = $event.detail.w; h = $event.detail.h; center()"
    x-on:mouseup.window="dragging = false" x-on:touchend.window="dragging = false"
    x-on:mousemove.window="move($event)" x-on:touchmove.window="move($event)"
>
    {{-- Left: the photo, as in the viewer --}}
    <div class="relative flex min-h-[40vh] flex-1 flex-col lg:min-h-0">
        <div class="flex h-12 shrink-0 items-center justify-between border-b border-white/10 px-3">
            <a href="{{ route('shares.photos.show', ['gallery' => $gallery, 'photo' => $photo]) }}" class="rounded-full p-2 text-zinc-300 hover:bg-white/10 hover:text-white" aria-label="{{ __('Back to photo') }}">
                <x-icon name="arrow-left" class="size-5" />
            </a>
            <a href="{{ route('shares.prints.cart', ['gallery' => $gallery]) }}" class="inline-flex items-center gap-2 rounded-full px-3 py-1.5 text-sm text-zinc-200 hover:bg-white/10">
                <x-icon name="shopping-cart" class="size-5" /> {{ __('Cart') }} ({{ $this->cartCount }})
            </a>
        </div>
        <div class="flex flex-1 items-center justify-center p-4 lg:p-8">
            <img src="{{ $photoUrl }}" alt="{{ $photo->name }}" class="max-h-[36vh] max-w-full object-contain lg:max-h-[calc(100dvh-8rem)]" />
        </div>
    </div>

    {{-- Right: the product panel --}}
    <aside class="flex w-full flex-col border-white/10 bg-zinc-900 lg:h-dvh lg:w-[30rem] lg:border-l">
        @if (! $category)
            {{-- Step 1: pick a product --}}
            <div class="flex-1 overflow-y-auto px-6 py-8">
                <h1 class="text-center text-2xl font-semibold uppercase tracking-[0.12em]" style="color: var(--color-accent)">{{ __('Select a product') }}</h1>
                <p class="mt-2 text-center text-sm text-zinc-400">{{ $photo->name }}</p>

                <div class="mt-8 grid grid-cols-2 gap-5">
                    @foreach ($this->groups as $cat => $rows)
                        @php($sample = $rows->first()['product'])
                        @php($c = \App\Services\Prints\PrintCrop::size($photo, $sample))
                        <button type="button" wire:key="cat-{{ $cat }}" wire:click="chooseCategory('{{ $cat }}')" class="group text-left">
                            <div class="flex aspect-square items-center justify-center rounded-md bg-gradient-to-br from-zinc-100 to-zinc-300 p-6 transition group-hover:brightness-105">
                                @include('partials.print-mockup', ['cat' => $cat, 'style' => $mockStyle($c), 'small' => true, 'color' => $sample->options['color'][0] ?? null])
                            </div>
                            <p class="mt-2 text-lg font-medium group-hover:underline" style="color: var(--color-accent)">{{ $sample->categoryLabel() }}</p>
                            <p class="text-sm text-zinc-300">{{ __('From') }} {{ $this->money($rows->min('price_cents')) }}</p>
                        </button>
                    @endforeach
                </div>
            </div>
        @else
            {{-- Step 2: the product --}}
            @php([$pitch, $details] = $this->blurb($category))
            <div class="flex h-12 shrink-0 items-center border-b border-white/10 px-3">
                <button type="button" wire:click="back" class="rounded-full p-2 text-zinc-300 hover:bg-white/10 hover:text-white" aria-label="{{ __('All products') }}">
                    <x-icon name="arrow-left" class="size-5" />
                </button>
            </div>
            <div class="flex-1 overflow-y-auto">
                {{-- Preview / crop --}}
                <div class="flex aspect-[4/3] items-center justify-center bg-gradient-to-br from-zinc-100 to-zinc-300 p-8">
                    <div x-show="! editing" class="flex h-full w-full items-center justify-center" wire:key="preview-{{ $productId }}-{{ implode('-', $options) }}">
                        <div class="flex h-full w-full items-center justify-center">
                            @include('partials.print-mockup', ['cat' => $category, 'style' => $mockStyle($this->crop), 'small' => false, 'color' => $options['color'] ?? null])
                        </div>
                    </div>
                    <div x-show="editing" x-cloak>
                        <div class="relative select-none">
                            <img x-ref="cropimg" src="{{ $photoUrl }}" alt="" class="block max-h-[16rem] w-auto max-w-full" draggable="false" />
                            <div class="absolute cursor-move" style="border:2px solid #fff;box-shadow:0 0 0 9999px rgba(0,0,0,.55);touch-action:none"
                                :style="`border:2px solid #fff;box-shadow:0 0 0 9999px rgba(0,0,0,.55);touch-action:none;left:${x*100}%;top:${y*100}%;width:${w*100}%;height:${h*100}%`"
                                x-on:mousedown.prevent="start($event)" x-on:touchstart.prevent="start($event)"></div>
                        </div>
                    </div>
                </div>
                <div class="mt-3 text-center">
                    @if ($this->crop['w'] < 0.999 || $this->crop['h'] < 0.999)
                        <button type="button" class="text-sm text-zinc-300 underline-offset-4 hover:underline" x-on:click="editing = ! editing"
                            x-text="editing ? @js(__('Done')) : @js(__('Edit crop'))"></button>
                        <p class="text-xs text-zinc-500" x-show="editing">{{ __('Drag the box to choose what gets printed.') }}</p>
                    @else
                        <p class="text-xs text-zinc-500">{{ __('The whole photo fits this size.') }}</p>
                    @endif
                </div>

                <div class="space-y-6 px-6 pb-8 pt-4">
                    <div>
                        <h1 class="text-2xl font-semibold uppercase tracking-[0.08em]" style="color: var(--color-accent)">{{ $this->product?->categoryLabel() }}</h1>
                        @if ($this->price !== null)<p class="text-zinc-200">{{ $this->money($this->price) }}</p>@endif
                        <p class="mt-2 text-sm leading-relaxed text-zinc-300">{{ $pitch }}</p>
                    </div>

                    <div>
                        <p class="mb-2 text-sm font-semibold">{{ __('Size') }} <span class="font-normal text-zinc-500">({{ __('inches') }})</span></p>
                        <div class="flex flex-wrap gap-2">
                            @foreach ($this->groups->get($category, collect()) as $row)
                                @php($p = $row['product'])
                                @php($q = $this->quality($p))
                                <button type="button" wire:key="p-{{ $p->id }}" wire:click="choose({{ $p->id }})" @disabled($q === 'low')
                                    title="{{ $q === 'low' ? __('This photo is too small for this size') : ($q === 'soft' ? __('May look a little soft at this size') : $this->money($row['price_cents'])) }}"
                                    class="rounded border px-3 py-1 text-sm disabled:cursor-not-allowed disabled:opacity-30 {{ $p->id === $productId ? 'border-transparent bg-(--color-accent) text-(--color-accent-foreground)' : 'border-zinc-500 text-zinc-200 hover:border-zinc-300' }}">
                                    {{ str_replace('x', ' x ', $p->sizeLabel()) }}@if ($q === 'soft')<span class="text-amber-400">*</span>@endif
                                </button>
                            @endforeach
                        </div>
                        @if ($this->product && $this->quality($this->product) === 'soft')
                            <p class="mt-2 text-xs text-amber-400">* {{ __('This size may look a little soft from this photo.') }}</p>
                        @endif
                    </div>

                    @foreach ($this->product?->options ?? [] as $key => $values)
                        <div wire:key="opt-{{ $key }}">
                            <p class="mb-2 text-sm font-semibold">{{ __(\App\Models\PrintProduct::OPTION_LABELS[$key] ?? ucfirst($key)) }}
                                <span class="font-normal text-zinc-400">· {{ ucfirst($options[$key] ?? $values[0]) }}</span></p>
                            <div class="flex flex-wrap gap-2">
                                @foreach ($values as $value)
                                    <button type="button" wire:click="setOption('{{ $key }}', '{{ $value }}')" title="{{ ucfirst($value) }}" aria-label="{{ ucfirst($value) }}"
                                        class="size-9 rounded-full border-2 {{ ($options[$key] ?? $values[0]) === $value ? 'border-(--color-accent) ring-2 ring-(--color-accent) ring-offset-2 ring-offset-zinc-900' : 'border-zinc-600' }}"
                                        style="background: {{ \App\Models\PrintProduct::SWATCHES[$value] ?? '#888' }}"></button>
                                @endforeach
                            </div>
                        </div>
                    @endforeach

                    <div>
                        <p class="mb-2 text-sm font-semibold">{{ __('Quantity') }}</p>
                        <div class="inline-flex items-center overflow-hidden rounded-full border border-zinc-500">
                            <button type="button" class="px-4 py-1.5 text-zinc-300 hover:bg-white/10" wire:click="$set('copies', {{ max(1, $copies - 1) }})" aria-label="{{ __('Fewer') }}">−</button>
                            <span class="min-w-10 border-x border-zinc-500 px-3 py-1.5 text-center tabular-nums">{{ $copies }}</span>
                            <button type="button" class="px-4 py-1.5 text-zinc-300 hover:bg-white/10" wire:click="$set('copies', {{ min(\App\Services\Prints\PrintCart::MAX_COPIES, $copies + 1) }})" aria-label="{{ __('More') }}">+</button>
                        </div>
                        @error('copies') <p class="mt-2 text-sm text-red-400">{{ $message }}</p> @enderror
                    </div>

                    <div x-data="{ open: true }" class="border-t border-white/10 pt-4">
                        <button type="button" class="flex w-full items-center justify-between text-sm font-medium" style="color: var(--color-accent)" x-on:click="open = ! open">
                            {{ __('Product description') }} <span x-text="open ? '−' : '+'"></span>
                        </button>
                        <p x-show="open" class="mt-3 text-sm leading-relaxed text-zinc-300">{{ $details }}</p>
                    </div>
                </div>
            </div>

            {{-- Sticky add to cart --}}
            <div class="shrink-0 border-t border-white/10 bg-zinc-900 p-4">
                @if ($added)
                    <p class="mb-3 text-center text-sm text-emerald-400">✓ {{ __('Added to your cart.') }}</p>
                    <div class="grid grid-cols-2 gap-2">
                        <button type="button" wire:click="back" class="rounded-full border border-zinc-500 px-4 py-2.5 text-sm hover:bg-white/10">{{ __('Add another product') }}</button>
                        <a href="{{ route('shares.prints.cart', ['gallery' => $gallery]) }}" class="rounded-full bg-(--color-accent) px-4 py-2.5 text-center text-sm font-semibold text-(--color-accent-foreground)">{{ __('Checkout') }} ({{ $this->cartCount }})</a>
                    </div>
                    <a href="{{ route('shares.show', ['gallery' => $gallery, 'slug' => $gallery->slug]) }}" class="mt-3 block text-center text-xs text-zinc-400 hover:underline">{{ __('Keep browsing the gallery') }}</a>
                @else
                    <button type="button" x-on:click="$wire.add(x, y)" wire:loading.attr="disabled"
                        class="w-full rounded-full bg-(--color-accent) px-5 py-3 text-base font-semibold text-(--color-accent-foreground) disabled:opacity-60">
                        {{ __('Add to cart') }}@if ($this->price !== null) · {{ $this->money($this->price * max(1, (int) $copies)) }}@endif
                    </button>
                @endif
            </div>
        @endif
    </aside>
</div>
