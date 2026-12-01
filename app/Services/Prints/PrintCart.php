<?php

namespace App\Services\Prints;

use App\Models\Gallery;
use App\Models\Photo;
use App\Models\PrintProduct;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * A visitor's print cart for one gallery, kept in the session (Eugene fork print store).
 * Only ids, copies and crops are stored; prices are always recomputed from the gallery's sheet.
 */
class PrintCart
{
    public const MAX_COPIES = 20;

    public const MAX_LINES = 100;

    public function __construct(protected PrintPricing $pricing) {}

    protected function key(Gallery $gallery): string
    {
        return 'prints.cart.'.$gallery->id;
    }

    /** @return array<string, array{photo_id: int, product_id: int, copies: int, crop: array, options?: array}> */
    public function raw(Gallery $gallery): array
    {
        return session($this->key($gallery), []);
    }

    public function count(Gallery $gallery): int
    {
        return (int) array_sum(array_column($this->raw($gallery), 'copies'));
    }

    public function add(Gallery $gallery, Photo $photo, PrintProduct $product, int $copies, array $crop, array $options = []): void
    {
        $cart = $this->raw($gallery);
        if (count($cart) >= self::MAX_LINES) {
            return;
        }
        $cart[(string) Str::ulid()] = [
            'photo_id' => $photo->id,
            'product_id' => $product->id,
            'copies' => max(1, min(self::MAX_COPIES, $copies)),
            'crop' => $crop,
            'options' => $product->resolveOptions($options),
        ];
        session([$this->key($gallery) => $cart]);
    }

    public function setCopies(Gallery $gallery, string $line, int $copies): void
    {
        $cart = $this->raw($gallery);
        if (isset($cart[$line])) {
            $cart[$line]['copies'] = max(1, min(self::MAX_COPIES, $copies));
            session([$this->key($gallery) => $cart]);
        }
    }

    public function remove(Gallery $gallery, string $line): void
    {
        $cart = $this->raw($gallery);
        unset($cart[$line]);
        session([$this->key($gallery) => $cart]);
    }

    public function clear(Gallery $gallery): void
    {
        session()->forget($this->key($gallery));
    }

    /**
     * Cart lines that are still valid (photo in the gallery, product on its menu), priced now.
     *
     * @return Collection<int, array{line: string, photo: Photo, product: PrintProduct, copies: int, crop: array, options: array, unit_cents: int, total_cents: int}>
     */
    public function lines(Gallery $gallery): Collection
    {
        $menu = $this->pricing->menu($gallery)->keyBy(fn ($row) => $row['product']->id);
        $raw = collect($this->raw($gallery));
        $photos = Photo::where('gallery_id', $gallery->id)->whereIn('id', $raw->pluck('photo_id')->unique())->get()->keyBy('id');

        return $raw->map(function (array $item, string $line) use ($menu, $photos) {
            $photo = $photos->get($item['photo_id']);
            $row = $menu->get($item['product_id']);
            if (! $photo || ! $row || $photo->isArchived()) {
                return null;
            }

            return [
                'line' => $line,
                'photo' => $photo,
                'product' => $row['product'],
                'copies' => (int) $item['copies'],
                'crop' => PrintCrop::make($photo, $row['product'], $item['crop']['x'] ?? null, $item['crop']['y'] ?? null),
                'options' => $row['product']->resolveOptions($item['options'] ?? []),
                'unit_cents' => $row['price_cents'],
                'total_cents' => $row['price_cents'] * (int) $item['copies'],
            ];
        })->filter()->values();
    }
}
