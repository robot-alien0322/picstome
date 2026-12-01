<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A lab product clients can order (Eugene fork print store). Costs come from Prodigi quotes
 * (prints:sync-costs) and are stored in US cents.
 */
class PrintProduct extends Model
{
    protected $guarded = [];

    public const CATEGORIES = [
        'print' => 'Photo prints',
        'fine_art' => 'Fine art prints',
        'framed' => 'Framed prints',
        'framed_mat' => 'Matted frames',
        'canvas' => 'Canvas',
        'metal' => 'Metal',
    ];

    /** Labels and swatches for client options. */
    public const OPTION_LABELS = [
        'color' => 'Frame color',
    ];

    public const SWATCHES = [
        'black' => '#1c1c1c',
        'white' => '#f4f4f2',
        'natural' => '#c9a27c',
        'brown' => '#5a3a24',
        'dark grey' => '#4a4a4a',
        'light grey' => '#bdbdbd',
        'gold' => '#c8a64b',
        'silver' => '#c0c0c0',
    ];

    protected function casts(): array
    {
        return [
            'attributes' => 'array',
            'options' => 'array',
            'print_area' => 'array',
            'active' => 'boolean',
            'costs_synced_at' => 'datetime',
            'width_in' => 'float',
            'height_in' => 'float',
        ];
    }

    public function scopeActive(Builder $query): void
    {
        $query->where('active', true)->orderBy('position')->orderBy('id');
    }

    public function categoryLabel(): string
    {
        return self::CATEGORIES[$this->category] ?? $this->category;
    }

    /**
     * Size of the printed picture in inches. Usually the product size; for matted frames it's the
     * window in the mat (from Prodigi's print area at 300 ppi), which is smaller and a different shape.
     *
     * @return array{0: float, 1: float}
     */
    public function printInches(): array
    {
        if ($this->category === 'framed_mat' && ! empty($this->print_area['w']) && ! empty($this->print_area['h'])) {
            return [$this->print_area['w'] / 300, $this->print_area['h'] / 300];
        }

        return [$this->width_in, $this->height_in];
    }

    /** Long side over short side of the printed picture, e.g. 1.5 for 4x6. */
    public function aspectRatio(): float
    {
        [$w, $h] = $this->printInches();
        $long = max($w, $h);
        $short = min($w, $h);

        return $short > 0 ? $long / $short : 1.0;
    }

    public function sizeLabel(): string
    {
        $fmt = fn (float $v) => rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');

        return $fmt($this->width_in).'x'.$fmt($this->height_in);
    }

    /**
     * Normalise client-chosen options: only known keys and allowed values; first value by default.
     *
     * @return array<string, string>
     */
    public function resolveOptions(array $chosen = []): array
    {
        $resolved = [];
        foreach ($this->options ?? [] as $key => $values) {
            $value = $chosen[$key] ?? null;
            $resolved[$key] = in_array($value, $values, true) ? $value : $values[0];
        }

        return $resolved;
    }

    /** Prodigi attributes for an order: fixed ones plus the client's options. */
    public function labAttributes(array $options = []): array
    {
        // getAttribute(): inside the model, $this->attributes is Eloquent's own property, not the column.
        return array_merge($this->getAttribute('attributes') ?? [], $this->resolveOptions($options));
    }

    /** "Black frame" style suffix for descriptions. */
    public static function describeOptions(array $options): string
    {
        return collect($options)->map(fn ($v, $k) => $k === 'color' ? ucfirst($v).' frame' : ucfirst($v))->implode(', ');
    }
}
