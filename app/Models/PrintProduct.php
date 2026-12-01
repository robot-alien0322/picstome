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
        'canvas' => 'Canvas',
        'metal' => 'Metal',
    ];

    protected function casts(): array
    {
        return [
            'attributes' => 'array',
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

    /** Long side over short side, e.g. 1.5 for 4x6. */
    public function aspectRatio(): float
    {
        $long = max($this->width_in, $this->height_in);
        $short = min($this->width_in, $this->height_in);

        return $short > 0 ? $long / $short : 1.0;
    }

    public function sizeLabel(): string
    {
        $fmt = fn (float $v) => rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');

        return $fmt($this->width_in).'x'.$fmt($this->height_in);
    }
}
