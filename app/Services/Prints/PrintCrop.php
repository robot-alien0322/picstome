<?php

namespace App\Services\Prints;

use App\Models\Photo;
use App\Models\PrintProduct;

/**
 * Crop geometry for a print (Eugene fork print store). The print is turned to match the photo
 * (landscape photo -> landscape print), and the crop is the largest box of the print's shape
 * that fits the photo. Positions are fractions of the photo, so they survive any resize.
 */
class PrintCrop
{
    /** @return array{w: float, h: float} crop size as fractions of the photo */
    public static function size(Photo $photo, PrintProduct $product): array
    {
        $pw = max(1, (int) $photo->width);
        $ph = max(1, (int) $photo->height);
        $ratio = $product->aspectRatio();
        $printAspect = $pw >= $ph ? $ratio : 1 / $ratio; // width / height of the print, turned like the photo
        $photoAspect = $pw / $ph;

        return $printAspect >= $photoAspect
            ? ['w' => 1.0, 'h' => round($photoAspect / $printAspect, 6)]
            : ['w' => round($printAspect / $photoAspect, 6), 'h' => 1.0];
    }

    /**
     * Clamp a requested top-left position and return the full crop.
     *
     * @return array{x: float, y: float, w: float, h: float}
     */
    public static function make(Photo $photo, PrintProduct $product, ?float $x = null, ?float $y = null): array
    {
        ['w' => $w, 'h' => $h] = self::size($photo, $product);
        $x ??= (1 - $w) / 2;
        $y ??= (1 - $h) / 2;

        return [
            'x' => round(min(max($x, 0), 1 - $w), 6),
            'y' => round(min(max($y, 0), 1 - $h), 6),
            'w' => $w,
            'h' => $h,
        ];
    }

    /** Pixels per inch the print gets from this photo after cropping (long side). */
    public static function ppi(Photo $photo, PrintProduct $product): ?int
    {
        if (! $photo->width || ! $photo->height) {
            return null;
        }
        ['w' => $w, 'h' => $h] = self::size($photo, $product);
        $longPx = max($photo->width * $w, $photo->height * $h);

        [$iw, $ih] = $product->printInches();

        return (int) floor($longPx / max($iw, $ih));
    }

    /** 'good' | 'soft' (may look soft) | 'low' (too small to print well), or null when unknown. */
    public static function quality(Photo $photo, PrintProduct $product): ?string
    {
        $ppi = self::ppi($photo, $product);

        return match (true) {
            $ppi === null => null,
            $ppi >= 150 => 'good',
            $ppi >= 100 => 'soft',
            default => 'low',
        };
    }
}
