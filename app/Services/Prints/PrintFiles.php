<?php

namespace App\Services\Prints;

use App\Models\PrintOrderItem;
use App\Services\LocalImageService;
use App\Support\RenderSlots;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Imagick;
use RuntimeException;

/**
 * Print-ready files for the lab (Eugene fork print store): the full-resolution original, turned upright
 * and cropped exactly as the client framed it, stored at home (Garage) and handed to Prodigi through a
 * signed link that expires.
 */
class PrintFiles
{
    public const DISK = 's3';

    public function render(PrintOrderItem $item): string
    {
        $photo = $item->photo;
        if (! $photo || ! $photo->path) {
            throw new RuntimeException("Item #{$item->id}: the photo is gone.");
        }

        $target = 'print-files/'.$item->order->ulid.'/'.$item->id.'.jpg';
        if ($item->print_file_path === $target && Storage::disk(self::DISK)->exists($target)) {
            return $target;
        }

        $dir = storage_path('app/print-files-tmp');
        if (! is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $extension = strtolower(pathinfo($photo->path, PATHINFO_EXTENSION)) ?: 'jpg';
        $source = $dir.'/src-'.Str::ulid().'.'.$extension;
        $output = $dir.'/out-'.Str::ulid().'.jpg';

        try {
            $in = Storage::disk(LocalImageService::sourceDisk($photo->diskOrDefault()))->readStream($photo->path);
            if (! is_resource($in)) {
                throw new RuntimeException("Item #{$item->id}: could not read the original.");
            }
            $out = fopen($source, 'w');
            stream_copy_to_stream($in, $out);
            fclose($in);
            fclose($out);

            RenderSlots::run(function () use ($source, $output, $item) {
                $image = new Imagick($source);
                $image->autoOrient();
                $w = $image->getImageWidth();
                $h = $image->getImageHeight();
                $c = $item->crop;

                $cw = max(1, (int) round($c['w'] * $w));
                $ch = max(1, (int) round($c['h'] * $h));
                $cx = min(max(0, (int) round($c['x'] * $w)), $w - $cw);
                $cy = min(max(0, (int) round($c['y'] * $h)), $h - $ch);

                $image->cropImage($cw, $ch, $cx, $cy);
                $image->setImagePage(0, 0, 0, 0);
                $image->setImageFormat('jpeg');
                $image->setImageCompressionQuality(95);
                $image->writeImage($output);
                $image->clear();
            });

            Storage::disk(self::DISK)->put($target, fopen($output, 'r'));
        } finally {
            @unlink($source);
            @unlink($output);
        }

        $item->forceFill(['print_file_path' => $target])->save();

        return $target;
    }

    /**
     * A link Prodigi can download the file from. PRINTS_FILE_BASE_URL can point it at a public host
     * (the sandbox itself is LAN only, so a sandbox order can't fetch its files).
     */
    public function url(PrintOrderItem $item): string
    {
        $relative = URL::temporarySignedRoute('prints.file', now()->addDays(14), ['item' => $item->id], absolute: false);
        $base = rtrim((string) (config('fork.prints.file_base_url') ?: config('app.url')), '/');

        return $base.$relative;
    }
}
