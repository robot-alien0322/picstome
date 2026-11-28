<?php

namespace App\Console\Commands;

use App\Models\Gallery;
use App\Models\GalleryActivity;
use App\Models\Photo;
use App\Models\PhotoVersion;
use App\Services\GalleryArchiveService;
use App\Services\StorageUsageService;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Eugene fork: R2 tiering.
 *
 * Active galleries get a copy of their photos (and current ZIPs) on Cloudflare R2, so full-size and
 * ZIP downloads are served from R2 instead of the home upload. Garage ("home") always keeps every
 * photo, which makes it the backup, keeps display URLs (thumbnails, /media) working, and makes moving
 * a gallery home cheap: switch it back and delete the R2 copy.
 *
 * Only processed image files move; videos/PDFs and photos still processing stay home. Grid thumbnails
 * (thumb_path) never go to R2: they are only ever shown from the home copy.
 */
class TierGalleriesCommand extends Command
{
    protected $signature = 'galleries:tier
        {gallery?* : Gallery ids (not needed with --auto)}
        {--to= : r2 or home}
        {--auto : Policy: active galleries to R2, galleries quiet for the configured days back home}
        {--keep-home : With --to=home: keep the gallery home until a client visits or downloads again}
        {--dry-run : Only show what would move}
        {--check : Only verify R2 against the database and repair (also runs first with --auto)}';

    protected $description = 'Eugene fork: move galleries\' downloads between Cloudflare R2 and home (Garage)';

    private string $r2;

    private string $home;

    public function handle(GalleryArchiveService $archives): int
    {
        $cfg = config('fork.r2_tiering');
        $this->r2 = $cfg['disk'];
        $this->home = $cfg['home_disk'];

        if ($this->option('check')) {
            return $this->heal(app(GalleryArchiveService::class)) > 0 ? self::FAILURE : self::SUCCESS;
        }

        if ($this->option('auto')) {
            if (! $cfg['enabled']) {
                $this->info('R2 tiering is turned off (PICSTOME_R2_TIERING).');

                return self::SUCCESS;
            }
            $this->heal(app(GalleryArchiveService::class));
            [$up, $down] = $this->plan((int) $cfg['active_days'], (int) $cfg['quiet_minutes']);
        } else {
            $to = $this->option('to');
            $ids = $this->argument('gallery');
            if (! in_array($to, ['r2', 'home'], true) || $ids === []) {
                $this->error('Give gallery ids and --to=r2 or --to=home (or use --auto).');

                return self::FAILURE;
            }
            $galleries = Gallery::whereIn('id', $ids)->get();
            [$up, $down] = $to === 'r2' ? [$galleries, collect()] : [collect(), $galleries];

            // Pin first, so ZIPs built meanwhile already land at home (GalleryArchiveService::diskFor).
            if (! $this->option('dry-run')) {
                if ($to === 'r2') {
                    Gallery::whereIn('id', $ids)->update(['r2_keep_home_at' => null]);
                } elseif ($this->option('keep-home')) {
                    Gallery::whereIn('id', $ids)->update(['r2_keep_home_at' => now()]);
                    $this->info('Kept home until a client visits or downloads: #'.implode(', #', $ids));
                }
            }
        }

        if ($up->isEmpty() && $down->isEmpty()) {
            $this->info('Nothing to move.');

            return self::SUCCESS;
        }

        $failed = 0;
        foreach ($up as $gallery) {
            $failed += $this->move($gallery, $this->home, $this->r2, $archives);
        }
        foreach ($down as $gallery) {
            $failed += $this->move($gallery, $this->r2, $this->home, $archives);
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Self-heal: make sure everything the database says is on R2 really is (e.g. after files were deleted
     * in the Cloudflare dashboard). Missing photos are copied up again from home; a missing ZIP is marked
     * expired so it gets rebuilt (galleries:prepare-downloads, or the next "Download all").
     * One listing per gallery. Returns the number of files that could not be repaired.
     */
    private function heal(GalleryArchiveService $archives): int
    {
        $galleryIds = Photo::where('disk', $this->r2)->distinct()->pluck('gallery_id')
            ->merge(\App\Models\GalleryArchive::where('disk', $this->r2)->where('status', 'ready')
                ->whereNull('storage_deleted_at')->distinct()->pluck('gallery_id'))
            ->unique();

        $unfixed = 0;
        foreach (Gallery::whereIn('id', $galleryIds)->get() as $gallery) {
            $photos = $gallery->photos()->where('disk', $this->r2)->get();
            $versions = PhotoVersion::whereIn('photo_id', $gallery->photos()->select('id'))->where('disk', $this->r2)->get();
            $zips = \App\Models\GalleryArchive::where('gallery_id', $gallery->id)->where('disk', $this->r2)
                ->where('status', 'ready')->whereNull('storage_deleted_at')->whereNotNull('path')->get();

            $expected = [];
            foreach ([...$photos, ...$versions] as $row) {
                foreach (array_filter([$row->path, $row->raw_path]) as $path) {
                    $expected[$path] = true;
                }
            }
            $any = array_key_first($expected) ?? $zips->first()?->path;
            if ($any === null || ! preg_match('#^((?:.*?/)?galleries/[^/]+)/#', $any, $m)) {
                continue;
            }

            try {
                $present = array_flip(Storage::disk($this->r2)->allFiles($m[1]));
            } catch (\Throwable $e) {
                $this->warn("#{$gallery->id}: could not list R2 ({$e->getMessage()})");

                continue;
            }

            $missing = array_keys(array_diff_key($expected, $present));
            $fixed = 0;
            foreach ($missing as $path) {
                if ($this->copy($this->home, $this->r2, $path)) {
                    $fixed++;
                } else {
                    $unfixed++;
                    $this->warn("  #{$gallery->id} {$path}: missing on R2 and could not be copied from home");
                }
            }

            $lostZips = $zips->reject(fn ($a) => isset($present[$a->path]));
            foreach ($lostZips as $archive) {
                DB::table('gallery_archives')->where('id', $archive->id)
                    ->update(['status' => 'expired', 'expires_at' => now(), 'storage_deleted_at' => now()]);
            }

            if ($missing !== [] || $lostZips->isNotEmpty()) {
                $summary = sprintf('#%d %s: %d photo file(s) missing on R2, %d re-copied from home; %d ZIP(s) missing, marked for rebuild',
                    $gallery->id, $gallery->name, count($missing), $fixed, $lostZips->count());
                $this->warn($summary);
                Log::warning('galleries:tier heal '.$summary);
            }
        }

        return $unfixed;
    }

    /** @return array{0: Collection<int, Gallery>, 1: Collection<int, Gallery>} */
    private function plan(int $activeDays, int $quietMinutes): array
    {
        $cutoff = now()->subDays($activeDays);
        $isActive = fn (Gallery $g) => $g->created_at >= $cutoff
            || GalleryActivity::where('gallery_id', $g->id)->where('created_at', '>=', $cutoff)->exists();
        // A ZIP still building would go stale (its fingerprint includes the disk) and rebuild: wait for it.
        $isQuiet = fn (Gallery $g) => ! $g->photos()
            ->where(fn ($q) => $q->whereIn('status', ['pending', 'processing'])
                ->orWhere('uploaded_at', '>=', now()->subMinutes($quietMinutes)))
            ->exists()
            && ! \App\Models\GalleryArchive::where('gallery_id', $g->id)->whereIn('status', ['pending', 'building'])->exists();

        $withDisk = fn (string $disk) => Gallery::whereHas('photos', fn ($q) => $q->where('disk', $disk))->get();

        // Kept home (--keep-home) until a client shows up again; then the pin is cleared and it goes up.
        $keptHome = function (Gallery $g): bool {
            if (! $g->r2_keep_home_at) {
                return false;
            }
            if (GalleryActivity::where('gallery_id', $g->id)->where('created_at', '>', $g->r2_keep_home_at)->exists()) {
                DB::table('galleries')->where('id', $g->id)->update(['r2_keep_home_at' => null]);
                $this->line("#{$g->id} {$g->name}: client activity since it was kept home, back to normal tiering");

                return false;
            }

            return true;
        };

        $up = $withDisk($this->home)->filter(fn (Gallery $g) => $isActive($g) && $isQuiet($g) && ! $keptHome($g))->values();
        $down = $withDisk($this->r2)->filter(fn (Gallery $g) => ! $isActive($g) && $isQuiet($g))->values();

        return [$up, $down];
    }

    /** Returns the number of files that failed. */
    private function move(Gallery $gallery, string $from, string $to, GalleryArchiveService $archives): int
    {
        $label = "#{$gallery->id} {$gallery->name}";
        $toR2 = $to === $this->r2;

        $photos = $gallery->photos()->where('disk', $from)->where('status', 'processed')->get()
            ->filter(fn (Photo $p) => $p->isImage())->values();
        $versions = PhotoVersion::whereIn('photo_id', $gallery->photos()->select('id'))->where('disk', $from)->get()
            ->filter(fn (PhotoVersion $v) => $v->isImage())->values();
        $bytes = $photos->sum('stored_size') + $versions->sum('size');

        $this->line(sprintf('%s: %d photo(s), %d version(s), %.2f GB -> %s',
            $label, $photos->count(), $versions->count(), $bytes / 1e9, $toR2 ? 'R2' : 'home'));

        if ($this->option('dry-run') || ($photos->isEmpty() && $versions->isEmpty())) {
            return 0;
        }

        // ZIPs that are current now; they stay valid after the move (same content), so their
        // fingerprint is refreshed instead of rebuilding them.
        $current = $gallery->hasMany(\App\Models\GalleryArchive::class)->getQuery()
            ->where('status', 'ready')->whereNull('superseded_at')->whereNull('storage_deleted_at')->get()
            ->filter(fn ($a) => $a->fingerprint === $archives->fingerprint($gallery, $a->variant))->values();

        $failed = 0;
        $moved = ['photos' => [], 'versions' => []];
        foreach (['photos' => $photos, 'versions' => $versions] as $table => $rows) {
            foreach ($rows as $row) {
                $paths = array_values(array_filter([$row->path, $row->raw_path]));
                $ok = true;
                foreach ($paths as $path) {
                    if (! $this->copy($from, $to, $path)) {
                        $ok = false;
                        $failed++;
                        $this->warn("  could not copy {$path}");
                    }
                }
                if ($ok) {
                    // Older copies may have put the thumbnail on R2 too; clean it up when leaving R2.
                    $moved[$table][] = [$row->id, array_values(array_filter([...$paths, $row->thumb_path ?? null]))];
                }
            }
        }

        // Switch the rows without model events: same bytes, so no ZIP invalidation or updated_at bump.
        foreach (array_chunk(array_column($moved['photos'], 0), 500) as $ids) {
            DB::table('photos')->whereIn('id', $ids)->update(['disk' => $to]);
        }
        foreach (array_chunk(array_column($moved['versions'], 0), 500) as $ids) {
            DB::table('photo_versions')->whereIn('id', $ids)->update(['disk' => $to]);
        }

        // Refresh the current ZIPs' fingerprints now (they include the photo disk), before any slow ZIP
        // copy: otherwise galleries:prepare-downloads sees them as stale meanwhile and rebuilds them.
        foreach ($current as $archive) {
            $fingerprint = $archives->fingerprint($gallery, $archive->variant);
            $this->dropDuplicates($archive, $fingerprint);
            DB::table('gallery_archives')->where('id', $archive->id)->update(['fingerprint' => $fingerprint]);
        }

        // Moving home: the R2 copies are no longer used.
        if (! $toR2) {
            foreach ([...$moved['photos'], ...$moved['versions']] as [, $paths]) {
                Storage::disk($from)->delete($paths);
            }
        }

        // Moving home: bring the gallery's ZIPs home too, so nothing of it stays billed on R2.
        $zipsHome = 0;
        if (! $toR2) {
            $zips = \App\Models\GalleryArchive::where('gallery_id', $gallery->id)->where('disk', $from)
                ->where('status', 'ready')->whereNull('storage_deleted_at')->whereNotNull('path')->get();
            foreach ($zips as $zip) {
                if ($this->copy($from, $to, $zip->path)) {
                    Storage::disk($from)->delete($zip->path);
                    DB::table('gallery_archives')->where('id', $zip->id)->update(['disk' => $to]);
                    $current->firstWhere('id', $zip->id)?->setAttribute('disk', $to);
                    $zipsHome++;
                } else {
                    $failed++;
                    $this->warn("  could not copy ZIP {$zip->path}");
                }
            }
        }

        foreach ($current as $archive) {
            $archiveDisk = $archive->disk ?: $archives->disk();
            if ($toR2 && $archiveDisk !== $this->r2 && $archive->path) {
                if ($this->copy($archiveDisk, $this->r2, $archive->path)) {
                    Storage::disk($archiveDisk)->delete($archive->path);
                    $archive->disk = $this->r2;
                } else {
                    $failed++;
                    $this->warn("  could not copy ZIP {$archive->path}");
                }
            }
            DB::table('gallery_archives')->where('id', $archive->id)->update(['disk' => $archive->disk]);
        }

        StorageUsageService::forgetForGallery($gallery->id);
        Cache::forever("gallery:{$gallery->id}:cache_version", Photo::galleryCacheVersion($gallery->id) + 1);

        $summary = sprintf('%s: moved %d photo(s), %d version(s), %d ZIP(s) to %s, %d failed',
            $label, count($moved['photos']), count($moved['versions']), $toR2 ? $current->count() : $zipsHome, $toR2 ? 'R2' : 'home', $failed);
        $this->info($summary);
        Log::info('galleries:tier '.$summary);

        return $failed;
    }

    /**
     * Another row may already hold the fingerprint this ZIP is about to get (a rebuild started while the
     * gallery was moving). Same content, so that one goes: its file and its row (the key is unique).
     */
    private function dropDuplicates(\App\Models\GalleryArchive $archive, string $fingerprint): void
    {
        $others = \App\Models\GalleryArchive::where('gallery_id', $archive->gallery_id)
            ->where('variant', $archive->variant)->where('fingerprint', $fingerprint)
            ->where('id', '!=', $archive->id)->get();
        foreach ($others as $other) {
            if ($other->path && ! $other->storage_deleted_at) {
                try {
                    Storage::disk($other->disk ?: $this->home)->delete($other->path);
                } catch (\Throwable) {
                }
            }
            DB::table('gallery_archives')->where('id', $other->id)->delete();
            $this->line("  dropped duplicate ZIP #{$other->id} ({$other->variant}, {$other->status})");
        }
    }

    /** Copy one object between disks; skips when the target already has the same size. */
    private function copy(string $from, string $to, string $path): bool
    {
        $src = Storage::disk($from);
        $dst = Storage::disk($to);

        try {
            $size = $src->size($path);
        } catch (\Throwable) {
            // No source copy: fine only if the target already has the file (e.g. home always does).
            try {
                return $dst->exists($path);
            } catch (\Throwable) {
                return false;
            }
        }

        try {
            if ($dst->exists($path) && $dst->size($path) === $size) {
                return true;
            }
        } catch (\Throwable) {
        }

        $in = $src->readStream($path);
        if (! is_resource($in)) {
            return false;
        }

        try {
            $dst->writeStream($path, $in);
        } finally {
            if (is_resource($in)) {
                fclose($in);
            }
        }

        try {
            return $dst->size($path) === $size;
        } catch (\Throwable) {
            return false;
        }
    }
}
