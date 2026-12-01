<?php

use App\Models\Gallery;
use App\Models\PrintPriceSheet;
use App\Models\PrintPriceSheetItem;
use App\Models\PrintProduct;
use App\Services\Prints\PrintCatalog;
use App\Services\Prints\PrintPricing;
use App\Services\Prints\ProdigiClient;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Component;
use TallStackUi\Traits\Interactions;

/*
 * Print store settings (Eugene fork): the product menu, lab costs and price sheets.
 */
new class extends Component
{
    use Interactions;

    public ?int $sheetId = null;

    public string $name = '';

    public string $mode = 'cost_plus';

    public int $markupPercent = 100;

    public string $markupDollars = '0';

    public string $rounding = 'dollar';

    public string $newSheetName = '';

    /** @var array<int, string> product id => fixed price in dollars ('' = none) */
    public array $prices = [];

    /** @var array<int, bool> product id => offered */
    public array $enabled = [];

    public function mount(PrintCatalog $catalog): void
    {
        $catalog->ensureProducts();
        $catalog->ensureSheets($this->team());
        $this->selectSheet($this->sheets->firstWhere('is_default', true)?->id ?? $this->sheets->first()->id);
    }

    protected function team()
    {
        return Auth::user()->currentTeam;
    }

    #[Computed]
    public function sheets(): Collection
    {
        return PrintPriceSheet::where('team_id', $this->team()->id)->orderByDesc('is_default')->orderBy('name')->get();
    }

    #[Computed]
    public function sheet(): PrintPriceSheet
    {
        return PrintPriceSheet::where('team_id', $this->team()->id)->findOrFail($this->sheetId);
    }

    #[Computed]
    public function products(): Collection
    {
        return PrintProduct::active()->get();
    }

    public function selectSheet(int $id): void
    {
        $sheet = PrintPriceSheet::where('team_id', $this->team()->id)->findOrFail($id);
        $this->sheetId = $sheet->id;
        $this->name = $sheet->name;
        $this->mode = $sheet->mode;
        $this->markupPercent = $sheet->markup_percent;
        $this->markupDollars = number_format($sheet->markup_cents / 100, 2, '.', '');
        $this->rounding = $sheet->rounding;

        $items = $sheet->items()->get()->keyBy('print_product_id');
        $this->prices = [];
        $this->enabled = [];
        foreach ($this->products as $product) {
            $item = $items->get($product->id);
            $this->enabled[$product->id] = $item?->enabled ?? true;
            $this->prices[$product->id] = $item?->price_cents ? number_format($item->price_cents / 100, 2, '.', '') : '';
        }
        unset($this->sheet);
    }

    public function save(): void
    {
        $this->validate([
            'name' => 'required|string|max:60',
            'mode' => 'required|in:cost_plus,fixed',
            'markupPercent' => 'required|integer|min:0|max:1000',
            'markupDollars' => 'required|numeric|min:0|max:1000',
            'rounding' => 'required|in:dollar,cents',
            'prices.*' => 'nullable|numeric|min:0|max:100000',
        ]);

        $sheet = $this->sheet;
        $sheet->update([
            'name' => $this->name,
            'mode' => $this->mode,
            'markup_percent' => $this->markupPercent,
            'markup_cents' => (int) round(((float) $this->markupDollars) * 100),
            'rounding' => $this->rounding,
        ]);

        foreach ($this->products as $product) {
            $price = trim((string) ($this->prices[$product->id] ?? ''));
            PrintPriceSheetItem::updateOrCreate(
                ['print_price_sheet_id' => $sheet->id, 'print_product_id' => $product->id],
                [
                    'enabled' => (bool) ($this->enabled[$product->id] ?? true),
                    'price_cents' => $price === '' ? null : (int) round(((float) $price) * 100),
                ],
            );
        }

        unset($this->sheet, $this->sheets);
        $this->toast()->success(__('Price sheet saved.'))->send();
    }

    public function addSheet(): void
    {
        $this->validate(['newSheetName' => 'required|string|max:60']);
        $sheet = PrintPriceSheet::create([
            'team_id' => $this->team()->id, 'name' => $this->newSheetName,
            'mode' => 'cost_plus', 'markup_percent' => 100, 'markup_cents' => 0, 'rounding' => 'dollar',
        ]);
        $this->newSheetName = '';
        unset($this->sheets);
        $this->selectSheet($sheet->id);
    }

    public function makeDefault(): void
    {
        PrintPriceSheet::where('team_id', $this->team()->id)->update(['is_default' => false]);
        $this->sheet->update(['is_default' => true]);
        unset($this->sheet, $this->sheets);
        $this->toast()->success(__('Default sheet for new galleries updated.'))->send();
    }

    public function deleteSheet(): void
    {
        $sheet = $this->sheet;
        if ($sheet->is_default) {
            $this->toast()->error(__('Make another sheet the default first.'))->send();

            return;
        }
        $sheet->delete(); // galleries using it fall back to the default sheet
        unset($this->sheets);
        $this->selectSheet($this->sheets->firstWhere('is_default', true)->id);
    }

    public function refreshCosts(PrintCatalog $catalog): void
    {
        $result = $catalog->syncCosts();
        unset($this->products);

        $result['failed']
            ? $this->toast()->warning(__('Updated :n, failed :f: :skus', ['n' => $result['updated'], 'f' => count($result['failed']), 'skus' => implode(', ', array_keys($result['failed']))]))->send()
            : $this->toast()->success(__('Lab costs updated for :n products.', ['n' => $result['updated']]))->send();
    }

    /** Live preview of a row with the unsaved form values. */
    public function preview(PrintProduct $product): array
    {
        $pricing = app(PrintPricing::class);
        $draft = new PrintPriceSheet([
            'mode' => $this->mode,
            'markup_percent' => (int) $this->markupPercent,
            'markup_cents' => (int) round(((float) $this->markupDollars) * 100),
            'rounding' => $this->rounding,
        ]);
        $fixed = trim((string) ($this->prices[$product->id] ?? ''));
        $item = new PrintPriceSheetItem(['price_cents' => $fixed === '' ? null : (int) round(((float) $fixed) * 100)]);
        $price = $pricing->price($draft, $product, $item);

        return ['price' => $price, 'profit' => $pricing->profit($product, $price)];
    }

    public function money(?int $cents): string
    {
        return $cents === null ? '—' : '$'.number_format($cents / 100, 2);
    }

    #[Computed]
    public function galleries(): Collection
    {
        return Gallery::where('team_id', $this->team()->id)->latest()->get(['id', 'team_id', 'name', 'is_shared', 'prints_enabled', 'print_price_sheet_id', 'created_at']);
    }

    public function togglePrints(int $galleryId): void
    {
        $gallery = Gallery::where('team_id', $this->team()->id)->findOrFail($galleryId);
        $gallery->update(['prints_enabled' => ! $gallery->prints_enabled]);
        unset($this->galleries);
    }

    public function setGallerySheet(int $galleryId, ?string $sheetId): void
    {
        $gallery = Gallery::where('team_id', $this->team()->id)->findOrFail($galleryId);
        $sheet = $sheetId ? PrintPriceSheet::where('team_id', $this->team()->id)->find((int) $sheetId) : null;
        $gallery->update(['print_price_sheet_id' => $sheet?->id]);
        unset($this->galleries);
    }

    public function env(): string
    {
        return app(ProdigiClient::class)->env();
    }
}; ?>

<section class="mx-auto max-w-6xl">
    @include('partials.settings-heading')

    <x-settings.layout
        heading="{{ __('Print store') }}"
        subheading="{{ __('Products clients can order from their gallery, and what you charge.') }}"
    >
        <div class="space-y-6 md:-mr-0 md:w-[44rem] md:max-w-none">
            <div class="flex flex-wrap items-center gap-2 text-xs text-zinc-500">
                <span class="rounded-full px-2 py-0.5 {{ $this->env() === 'live' ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-800' }}">
                    {{ $this->env() === 'live' ? __('Prodigi: live') : __('Prodigi: sandbox (test orders only)') }}
                </span>
                <span>{{ __('Shipping is charged at checkout from Prodigi\'s quote for the whole order.') }}</span>
            </div>

            {{-- Sheet picker --}}
            <div class="flex flex-wrap items-center gap-2">
                @foreach ($this->sheets as $s)
                    <button type="button" wire:key="sheet-{{ $s->id }}" wire:click="selectSheet({{ $s->id }})"
                        class="rounded-lg border px-3 py-1.5 text-sm {{ $s->id === $sheetId ? 'border-zinc-900 bg-zinc-900 text-white dark:border-white dark:bg-white dark:text-zinc-900' : 'border-zinc-200 dark:border-white/10' }}">
                        {{ $s->name }} @if ($s->is_default)<span class="opacity-70">· {{ __('default') }}</span>@endif
                    </button>
                @endforeach
                <form wire:submit="addSheet" class="flex items-center gap-2">
                    <x-ts-input wire:model="newSheetName" :placeholder="__('New sheet')" />
                    <x-ts-button type="submit" size="sm" variant="secondary">{{ __('Add') }}</x-ts-button>
                </form>
            </div>

            <form wire:submit="save" class="space-y-5">
                <div class="grid gap-4 sm:grid-cols-2">
                    <x-ts-input wire:model="name" :label="__('Sheet name')" />
                    <label class="block text-sm">
                        <span class="mb-1 block font-medium">{{ __('Pricing') }}</span>
                        <select wire:model.live="mode" class="w-full rounded-lg border-zinc-300 text-sm dark:border-white/10 dark:bg-zinc-900">
                            <option value="cost_plus">{{ __('Lab cost + markup (follows lab prices)') }}</option>
                            <option value="fixed">{{ __('Fixed prices I set') }}</option>
                        </select>
                    </label>
                    @if ($mode === 'cost_plus')
                        <x-ts-input wire:model.live.debounce.400ms="markupPercent" type="number" min="0" :label="__('Markup %')" />
                        <x-ts-input wire:model.live.debounce.400ms="markupDollars" type="number" step="0.01" min="0" :label="__('Plus per item ($)')" />
                        <label class="block text-sm">
                            <span class="mb-1 block font-medium">{{ __('Round prices') }}</span>
                            <select wire:model.live="rounding" class="w-full rounded-lg border-zinc-300 text-sm dark:border-white/10 dark:bg-zinc-900">
                                <option value="dollar">{{ __('Up to the whole dollar') }}</option>
                                <option value="cents">{{ __('To the cent') }}</option>
                            </select>
                        </label>
                    @endif
                </div>

                <div class="overflow-x-auto rounded-xl border border-zinc-200 dark:border-white/10">
                    <table class="w-full text-sm">
                        <thead class="bg-zinc-50 text-left text-xs uppercase tracking-wide text-zinc-500 dark:bg-white/5">
                            <tr>
                                <th class="px-3 py-2">{{ __('Offer') }}</th>
                                <th class="px-3 py-2">{{ __('Product') }}</th>
                                <th class="px-3 py-2 text-right">{{ __('Lab cost') }}</th>
                                <th class="px-3 py-2 text-right">{{ __('Ship alone') }}</th>
                                <th class="px-3 py-2">{{ $mode === 'fixed' ? __('Price ($)') : __('Override ($)') }}</th>
                                <th class="px-3 py-2 text-right">{{ __('Client pays') }}</th>
                                <th class="px-3 py-2 text-right">{{ __('You keep') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-zinc-100 dark:divide-white/5">
                            @php $lastCategory = null; @endphp
                            @foreach ($this->products as $product)
                                @php $row = $this->preview($product); @endphp
                                @if ($product->category !== $lastCategory)
                                    @php $lastCategory = $product->category; @endphp
                                    <tr><td colspan="7" class="bg-zinc-50/60 px-3 py-1.5 text-xs font-medium text-zinc-500 dark:bg-white/[0.03]">{{ $product->categoryLabel() }}</td></tr>
                                @endif
                                <tr wire:key="product-{{ $product->id }}">
                                    <td class="px-3 py-2"><input type="checkbox" wire:model.live="enabled.{{ $product->id }}" class="rounded"></td>
                                    <td class="px-3 py-2">{{ $product->sizeLabel() }} <span class="text-zinc-500">{{ $product->name }}</span></td>
                                    <td class="px-3 py-2 text-right tabular-nums">{{ $this->money($product->item_cost_cents) }}</td>
                                    <td class="px-3 py-2 text-right tabular-nums text-zinc-500">{{ $this->money($product->ship_budget_cents) }}</td>
                                    <td class="px-3 py-2"><input type="number" step="0.01" min="0" wire:model.live.debounce.500ms="prices.{{ $product->id }}" class="w-24 rounded-lg border-zinc-300 px-2 py-1 text-sm dark:border-white/10 dark:bg-zinc-900" placeholder="{{ $mode === 'fixed' ? '' : __('auto') }}"></td>
                                    <td class="px-3 py-2 text-right font-medium tabular-nums">{{ $this->money($row['price']) }}</td>
                                    <td class="px-3 py-2 text-right tabular-nums {{ ($row['profit'] ?? 0) < 0 ? 'text-red-600' : 'text-zinc-600 dark:text-zinc-300' }}">{{ $this->money($row['profit']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="text-xs text-zinc-500">
                    {{ __('"You keep" is after the lab and Stripe\'s 2.9%. "Ship alone" is Prodigi\'s budget shipping for that item by itself; orders with several items ship together for less.') }}
                    @if ($this->products->first()?->costs_synced_at)
                        {{ __('Costs updated :when.', ['when' => $this->products->max('costs_synced_at')->diffForHumans()]) }}
                    @endif
                </p>

                <div class="flex flex-wrap gap-2">
                    <x-ts-button type="submit" variant="primary" class="btn-ink">{{ __('Save sheet') }}</x-ts-button>
                    <x-ts-button type="button" variant="secondary" wire:click="refreshCosts" wire:loading.attr="disabled">{{ __('Refresh lab costs') }}</x-ts-button>
                    @unless ($this->sheet->is_default)
                        <x-ts-button type="button" variant="secondary" wire:click="makeDefault">{{ __('Make default') }}</x-ts-button>
                        <x-ts-button type="button" variant="secondary" wire:click="deleteSheet" wire:confirm="{{ __('Delete this price sheet? Galleries using it switch to the default sheet.') }}">{{ __('Delete') }}</x-ts-button>
                    @endunless
                </div>
            </form>

            {{-- Which galleries sell prints, and from which sheet --}}
            <div class="space-y-2 pt-4">
                <x-ts-heading size="md">{{ __('Galleries') }}</x-ts-heading>
                <p class="text-xs text-zinc-500">{{ __('Clients see "Order prints" only in shared galleries with prints on.') }}</p>
                <div class="divide-y divide-zinc-100 rounded-xl border border-zinc-200 text-sm dark:divide-white/5 dark:border-white/10">
                    @forelse ($this->galleries as $g)
                        <div wire:key="g-{{ $g->id }}" class="flex flex-wrap items-center gap-3 px-3 py-2">
                            <label class="flex min-w-0 flex-1 items-center gap-2">
                                <input type="checkbox" class="rounded" @checked($g->prints_enabled) wire:click="togglePrints({{ $g->id }})" />
                                <span class="truncate">{{ $g->name }}</span>
                                @unless ($g->is_shared)<span class="text-xs text-zinc-500">({{ __('not shared') }})</span>@endunless
                            </label>
                            <select class="rounded-lg border-zinc-300 py-1 text-sm dark:border-white/10 dark:bg-zinc-900"
                                x-on:change="$wire.setGallerySheet({{ $g->id }}, $event.target.value || null)">
                                <option value="">{{ __('Default sheet') }}</option>
                                @foreach ($this->sheets as $s)
                                    <option value="{{ $s->id }}" @selected($g->print_price_sheet_id === $s->id)>{{ $s->name }}</option>
                                @endforeach
                            </select>
                        </div>
                    @empty
                        <p class="px-3 py-2 text-zinc-500">{{ __('No galleries yet.') }}</p>
                    @endforelse
                </div>
            </div>
        </div>
    </x-settings.layout>
</section>
