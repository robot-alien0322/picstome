<?php

namespace App\Services\Prints;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Thin Prodigi Print API v4 client (Eugene fork print store).
 * Sandbox vs live is chosen by config('fork.prints.prodigi.env'); sandbox orders are never printed or billed.
 */
class ProdigiClient
{
    public const BASE_URLS = [
        'sandbox' => 'https://api.sandbox.prodigi.com/v4.0',
        'live' => 'https://api.prodigi.com/v4.0',
    ];

    public function env(): string
    {
        $env = config('fork.prints.prodigi.env', 'sandbox');

        return array_key_exists($env, self::BASE_URLS) ? $env : 'sandbox';
    }

    public function configured(): bool
    {
        return filled(config('fork.prints.prodigi.key'));
    }

    protected function http(): PendingRequest
    {
        if (! $this->configured()) {
            throw new RuntimeException('Prodigi API key is not set (PRODIGI_API_KEY).');
        }

        return Http::baseUrl(self::BASE_URLS[$this->env()])
            ->withHeaders(['X-API-Key' => config('fork.prints.prodigi.key')])
            ->acceptJson()
            ->timeout(30)
            ->retry(2, 500, throw: false);
    }

    /** @return array<string, mixed> */
    public function product(string $sku): array
    {
        return $this->http()->get('/products/'.rawurlencode($sku))->throw()->json('product') ?? [];
    }

    /**
     * Quote a cart. Each item: ['sku' => ..., 'copies' => n, 'attributes' => [...]].
     *
     * @param  array<int, array{sku: string, copies?: int, attributes?: array<string, string>}>  $items
     * @return array{items_cents: int, shipping_cents: int, total_cents: int}
     */
    public function quote(array $items, string $method = 'Budget', string $country = 'US'): array
    {
        $payload = [
            'shippingMethod' => $method,
            'destinationCountryCode' => $country,
            'currencyCode' => 'USD',
            'items' => array_map(fn (array $item) => [
                'sku' => $item['sku'],
                'copies' => $item['copies'] ?? 1,
                'attributes' => (object) ($item['attributes'] ?? []),
                'assets' => [['printArea' => 'default']],
            ], $items),
        ];

        $response = $this->http()->post('/quotes', $payload)->throw()->json();
        $summary = $response['quotes'][0]['costSummary'] ?? null;

        if (! $summary) {
            throw new RuntimeException('Prodigi returned no quote: '.json_encode($response['issues'] ?? $response));
        }

        $cents = fn (string $key) => (int) round(((float) ($summary[$key]['amount'] ?? 0)) * 100);

        return [
            'items_cents' => $cents('items'),
            'shipping_cents' => $cents('shipping'),
            'total_cents' => $cents('totalCost'),
        ];
    }
}
