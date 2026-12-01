<?php

use App\Models\PrintOrder;
use App\Models\PrintProduct;
use App\Services\Prints\PrintFulfillment;
use App\Services\Prints\PrintPricing;
use App\Services\Prints\ProdigiClient;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use TallStackUi\Traits\Interactions;

/*
 * Eugene fork print store: the photographer's print orders. Nothing goes to the lab until approved here.
 */
new class extends Component
{
    use Interactions;
    use WithPagination;

    public const TABS = [
        'approval' => ['paid', 'failed'],
        'progress' => ['approved', 'submitted'],
        'shipped' => ['shipped'],
        'cancelled' => ['cancelled'],
    ];

    #[Url]
    public string $tab = 'approval';

    protected function teamId(): int
    {
        return (int) Auth::user()->currentTeam?->id;
    }

    #[Computed]
    public function counts(): array
    {
        $byStatus = PrintOrder::where('team_id', $this->teamId())->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');

        return collect(self::TABS)->map(fn ($statuses) => (int) collect($statuses)->sum(fn ($s) => $byStatus[$s] ?? 0))->all();
    }

    #[Computed]
    public function orders()
    {
        $statuses = self::TABS[$this->tab] ?? self::TABS['approval'];

        return PrintOrder::where('team_id', $this->teamId())
            ->whereIn('status', $statuses)
            ->with(['items.photo', 'gallery'])
            ->latest('paid_at')->latest('id')
            ->paginate(15);
    }

    public function setTab(string $tab): void
    {
        $this->tab = array_key_exists($tab, self::TABS) ? $tab : 'approval';
        $this->resetPage();
        unset($this->orders);
    }

    protected function find(int $id): PrintOrder
    {
        return PrintOrder::where('team_id', $this->teamId())->findOrFail($id);
    }

    public function approve(int $id): void
    {
        $order = $this->find($id); // outside the try: someone else's order is a 404, not a toast
        try {
            app(PrintFulfillment::class)->approve($order);
            $this->toast()->success(__('Approved. Making the print files and sending it to the lab.'))->send();
        } catch (Throwable $e) {
            $this->toast()->error($e->getMessage())->send();
        }
        unset($this->orders, $this->counts);
    }

    public function cancel(int $id): void
    {
        $order = $this->find($id); // outside the try: someone else's order is a 404, not a toast
        try {
            app(PrintFulfillment::class)->cancel($order);
            $this->toast()->success(__('Order cancelled and refunded. The client has been emailed.'))->send();
        } catch (Throwable $e) {
            $this->toast()->error($e->getMessage())->send();
        }
        unset($this->orders, $this->counts);
    }

    public function checkStatus(int $id): void
    {
        $order = $this->find($id); // outside the try: someone else's order is a 404, not a toast
        try {
            app(PrintFulfillment::class)->refresh($order);
            $this->toast()->success(__('Status updated.'))->send();
        } catch (Throwable $e) {
            $this->toast()->error($e->getMessage())->send();
        }
        unset($this->orders, $this->counts);
    }

    public function money(?int $cents): string
    {
        return $cents === null ? '—' : '$'.number_format($cents / 100, 2);
    }

    /** Lab cost + Stripe fee estimate, and what's left. */
    public function margin(PrintOrder $order): ?array
    {
        if ($order->lab_cost_cents === null) {
            return null;
        }
        $percent = PrintPricing::STRIPE_PERCENT + ($order->tax_cents > 0 || config('fork.prints.stripe_tax') ? 0.5 : 0); // + Stripe Tax
        $stripe = (int) round($order->total_cents * $percent / 100) + PrintPricing::STRIPE_FIXED_CENTS;

        return ['lab' => $order->lab_cost_cents, 'stripe' => $stripe, 'tax' => (int) $order->tax_cents,
            'keep' => $order->total_cents - $order->tax_cents - $order->lab_cost_cents - $stripe];
    }

    public function env(): string
    {
        return app(ProdigiClient::class)->env();
    }
}; ?>

<section class="mx-auto max-w-5xl">
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <x-ts-heading level="1" size="xl">{{ __('Print orders') }}</x-ts-heading>
            <x-ts-subheading class="mt-1">{{ __('Clients pay when they order. Nothing goes to the lab until you approve it.') }}</x-ts-subheading>
        </div>
        <div class="flex items-center gap-2">
            <span class="rounded-full px-2 py-0.5 text-xs {{ $this->env() === 'live' ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-800' }}">
                {{ $this->env() === 'live' ? __('Lab: live') : __('Lab: sandbox (nothing is printed)') }}
            </span>
            <x-ts-button :href="route('settings.prints')" size="sm" variant="secondary" icon="cog-6-tooth">{{ __('Products & prices') }}</x-ts-button>
        </div>
    </div>

    <div class="mt-6 flex flex-wrap gap-2">
        @foreach (['approval' => __('Needs approval'), 'progress' => __('At the lab'), 'shipped' => __('Shipped'), 'cancelled' => __('Cancelled')] as $key => $label)
            <button type="button" wire:click="setTab('{{ $key }}')"
                class="rounded-full border px-3 py-1.5 text-sm {{ $tab === $key ? 'border-zinc-900 bg-zinc-900 text-white dark:border-white dark:bg-white dark:text-zinc-900' : 'border-zinc-200 dark:border-white/10' }}">
                {{ $label }} <span class="opacity-60">{{ $this->counts[$key] }}</span>
            </button>
        @endforeach
    </div>

    <div class="mt-5 space-y-4">
        @forelse ($this->orders as $order)
            @php($m = $this->margin($order))
            <div wire:key="order-{{ $order->id }}" class="rounded-xl border border-zinc-200 p-4 dark:border-white/10">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <p class="font-semibold">{{ $order->number() }} · {{ $order->customer_name ?: __('Client') }}</p>
                        <p class="text-sm text-zinc-500">
                            {{ $order->paid_at?->timezone(config('fork.display_timezone'))->format('M j, Y g:i a') }}
                            @if ($order->gallery) · {{ $order->gallery->name }} @endif
                            @if ($order->customer_email) · {{ $order->customer_email }} @endif
                        </p>
                    </div>
                    <span class="rounded-full px-2.5 py-1 text-xs font-medium
                        {{ match ($order->status) { 'paid' => 'bg-amber-100 text-amber-800', 'failed' => 'bg-red-100 text-red-800', 'shipped' => 'bg-emerald-100 text-emerald-800', 'cancelled' => 'bg-zinc-100 text-zinc-600', default => 'bg-sky-100 text-sky-800' } }}">
                        {{ __($order->statusLabel()) }}
                    </span>
                </div>

                @if ($order->notes)
                    <p class="mt-3 rounded-lg bg-red-50 p-2 text-sm text-red-800 dark:bg-red-500/10 dark:text-red-200">{{ $order->notes }}</p>
                @endif

                <div class="mt-4 grid gap-4 md:grid-cols-[1fr_16rem]">
                    <div class="space-y-2">
                        @foreach ($order->items as $item)
                            @php($c = $item->crop)
                            <div class="flex items-center gap-3 text-sm">
                                <div class="relative size-14 shrink-0 overflow-hidden rounded bg-zinc-100 dark:bg-white/5">
                                    @if ($item->photo)
                                        <img src="{{ $item->photo->thumbnail_url }}" alt="" class="absolute max-w-none"
                                            style="width: {{ 100 / $c['w'] }}%; height: {{ 100 / $c['h'] }}%; left: -{{ $c['x'] / $c['w'] * 100 }}%; top: -{{ $c['y'] / $c['h'] * 100 }}%" />
                                    @endif
                                </div>
                                <div class="min-w-0 flex-1">
                                    <p><span class="font-medium">{{ $item->copies }} ×</span> {{ \Illuminate\Support\Str::before($item->description, ' · ') }}</p>
                                    <p class="truncate text-zinc-500">
                                        {{ $item->photo?->name ?? __('photo deleted') }}
                                        @if ($item->photo && $order->gallery)
                                            · <a class="underline" target="_blank" href="{{ route('galleries.photos.show', ['gallery' => $order->gallery, 'photo' => $item->photo]) }}">{{ __('open') }}</a>
                                        @endif
                                        @if ($item->print_file_path) · {{ __('print file ready') }} @endif
                                    </p>
                                </div>
                                <span class="tabular-nums">{{ $this->money($item->unit_price_cents * $item->copies) }}</span>
                            </div>
                        @endforeach
                    </div>

                    <div class="space-y-3 text-sm">
                        <div class="rounded-lg bg-zinc-50 p-3 dark:bg-white/5">
                            <div class="flex justify-between"><span>{{ __('Client paid') }}</span><span class="font-medium tabular-nums">{{ $this->money($order->total_cents) }}</span></div>
                            @if ($m)
                                @if ($m['tax'])<div class="flex justify-between text-zinc-500"><span>{{ __('Sales tax (to the state)') }}</span><span class="tabular-nums">−{{ $this->money($m['tax']) }}</span></div>@endif
                                <div class="flex justify-between text-zinc-500"><span>{{ __('Lab + shipping') }}</span><span class="tabular-nums">−{{ $this->money($m['lab']) }}</span></div>
                                <div class="flex justify-between text-zinc-500"><span>{{ __('Stripe (est.)') }}</span><span class="tabular-nums">−{{ $this->money($m['stripe']) }}</span></div>
                                <div class="mt-1 flex justify-between border-t border-zinc-200 pt-1 font-medium dark:border-white/10"><span>{{ __('You keep') }}</span><span class="tabular-nums {{ $m['keep'] < 0 ? 'text-red-600' : '' }}">{{ $this->money($m['keep']) }}</span></div>
                            @endif
                        </div>
                        @php($a = $order->shipping_address ?? [])
                        @if ($a)
                            <p class="text-zinc-600 dark:text-zinc-300">
                                {{ $order->customer_name }}<br>
                                {{ $a['line1'] ?? '' }}@if (! empty($a['line2'])), {{ $a['line2'] }}@endif<br>
                                {{ $a['city'] ?? '' }}, {{ $a['state'] ?? '' }} {{ $a['postal_code'] ?? '' }}
                            </p>
                        @endif
                        @foreach ($order->tracking ?? [] as $t)
                            <p>{{ $t['carrier'] ?? __('Tracking') }}:
                                @if (! empty($t['url']))<a class="underline" target="_blank" href="{{ $t['url'] }}">{{ $t['number'] ?? __('track') }}</a>@else{{ $t['number'] ?? '' }}@endif
                            </p>
                        @endforeach
                        @if ($order->prodigi_order_id)
                            <p class="text-xs text-zinc-500">{{ __('Lab order') }}: {{ $order->prodigi_order_id }} @if ($order->prodigi_status)({{ $order->prodigi_status }})@endif</p>
                        @endif
                    </div>
                </div>

                <div class="mt-4 flex flex-wrap gap-2 border-t border-zinc-100 pt-3 dark:border-white/5">
                    @if ($order->status === 'paid')
                        <x-ts-button size="sm" variant="primary" class="btn-ink" wire:click="approve({{ $order->id }})" wire:confirm="{{ __('Send this order to the lab? :lab will be charged to your Prodigi account.', ['lab' => $this->money($order->lab_cost_cents)]) }}">{{ __('Approve & send to lab') }}</x-ts-button>
                    @elseif ($order->status === 'failed')
                        <x-ts-button size="sm" variant="primary" class="btn-ink" wire:click="approve({{ $order->id }})">{{ __('Try again') }}</x-ts-button>
                    @endif
                    @if (in_array($order->status, ['submitted', 'shipped'], true))
                        <x-ts-button size="sm" variant="secondary" wire:click="checkStatus({{ $order->id }})">{{ __('Check status') }}</x-ts-button>
                    @endif
                    @if (in_array($order->status, ['paid', 'approved', 'failed', 'submitted'], true))
                        <x-ts-button size="sm" variant="secondary" wire:click="cancel({{ $order->id }})" wire:confirm="{{ __('Cancel this order and refund :total to the client?', ['total' => $this->money($order->total_cents)]) }}">{{ __('Cancel & refund') }}</x-ts-button>
                    @endif
                </div>
            </div>
        @empty
            <div class="rounded-xl border border-dashed border-zinc-300 p-10 text-center text-sm text-zinc-500 dark:border-white/15">
                {{ $tab === 'approval' ? __('No orders waiting for you.') : __('Nothing here yet.') }}
            </div>
        @endforelse

        {{ $this->orders->links() }}
    </div>
</section>
