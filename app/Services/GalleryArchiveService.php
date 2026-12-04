<?php

namespace App\Services;

use App\Jobs\BuildGalleryArchive;
use App\Jobs\DeleteGalleryArchive;
use App\Models\Gallery;
use App\Models\GalleryArchive;
use App\Models\Photo;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\File;
use Illuminate\Support\Facades\Concurrency;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Flysystem\AwsS3V3\AwsS3V3Adapter;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Throwable;
use ZipStream\CompressionMethod;
use ZipStream\ZipStream;

/**
 * Builds and manages on-demand gallery ZIP archives.
 *
 * A ZIP is only created when a download is explicitly requested. The archive
 * contains the current processed images, videos and PDFs; RAW files are never
 * included because the processed JPEG already exists on the photo row. Stored
 * archives are invalidated as soon as the gallery content changes.
 */
class GalleryArchiveService
{
    public const VARIANTS = ['all', 'favorites'];

    public function enabled(): bool
    {
        return (bool) config('picstome.gallery_archives.enabled', true);
    }

    public function disk(): string
    {
        return (string) (config('picstome.gallery_archives.disk') ?: config('picstome.disk', 's3'));
    }

    /** Eugene fork: galleries kept home (galleries:tier --keep-home) get their ZIPs on the home disk, not R2. */
    public function diskFor(Gallery $gallery): string
    {
        $disk = $this->disk();
        $tiering = config('fork.r2_tiering');

        return $gallery->r2_keep_home_at && $disk === ($tiering['disk'] ?? 'r2') ? ($tiering['home_disk'] ?? 's3') : $disk;
    }

    public function ttlDays(): int
    {
        return max(1, (int) config('picstome.gallery_archives.ttl_days', 7));
    }

    public function urlTtlMinutes(): int
    {
        return max(1, (int) config('picstome.gallery_archives.url_ttl_minutes', 60));
    }

    public function findOrCreate(Gallery $gallery, string $variant = 'all', ?User $user = null): GalleryArchive
    {
        $variant = $this->normalizeVariant($variant);
        $fingerprint = $this->fingerprint($gallery, $variant);
        $filename = $this->filename($gallery, $variant);

        $archive = GalleryArchive::query()->createOrFirst(
            [
                'gallery_id' => $gallery->id,
                'variant' => $variant,
                'fingerprint' => $fingerprint,
            ],
            [
                'team_id' => $gallery->team_id,
                'status' => 'pending',
                'disk' => $this->diskFor($gallery),
                'filename' => $filename,
                'requested_by' => $user?->id,
            ],
        );

        if ($archive->wasRecentlyCreated) {
            $this->dispatchBuild($archive);

            return $archive;
        }

        if ($archive->isReady()) {
            return $archive;
        }

        if (($archive->isPending() || $archive->isBuilding()) && ! $this->isStale($archive)) {
            return $archive;
        }

        if ($archive->path) {
            DeleteGalleryArchive::dispatch($archive->id, $archive->path, $archive->disk ?: $this->disk());
        }

        $archive->update($this->resetAttributes($gallery, $variant, $user));
        $this->dispatchBuild($archive->refresh());

        return $archive->refresh();
    }

    public function regenerate(GalleryArchive $archive, ?User $user = null): GalleryArchive
    {
        $gallery = $archive->gallery;
        $variant = $archive->variant;

        $this->expire($archive);

        return $this->findOrCreate($gallery, $variant, $user);
    }

    public function fingerprint(Gallery $gallery, string $variant = 'all'): string
    {
        $variant = $this->normalizeVariant($variant);

        $photos = $this->photosQuery($gallery, $variant)
            ->select(['id', 'name', 'path', 'raw_path', 'disk', 'size', 'stored_size', 'stored_hash', 'current_version_id', 'version_count', 'status', 'favorited_at'])
            ->orderBy('id')
            ->get()
            ->map(function (Photo $photo) use ($variant): array {
                $data = [
                    'id' => $photo->id,
                    'name' => $photo->name,
                    'path' => $photo->path,
                    'raw_path' => $photo->raw_path,
                    'disk' => $photo->disk,
                    'size' => (int) $photo->size,
                    'stored_size' => (int) $photo->stored_size,
                    'status' => $photo->status,
                    // Eugene fork: what is in the file, not when the row was last touched. A favorite,
                    // a rating or moving a photo into a set saves the row but leaves the ZIP the same;
                    // a replacement or reprocess changes stored_hash / the version.
                    'stored_hash' => $photo->stored_hash,
                    'current_version_id' => $photo->current_version_id,
                    'version_count' => (int) $photo->version_count,
                ];

                if (self::splitVariant($variant)[0] === 'favorites') {
                    $data['favorited_at'] = $photo->favorited_at?->toIso8601String();
                }

                return $data;
            })
            ->all();

        return hash('sha256', json_encode([
            'content_version' => (int) config('picstome.gallery_archives.content_version', 1),
            'gallery' => [
                'name' => $gallery->name,
                'keep_original_size' => (bool) $gallery->keep_original_size,
            ],
            'photos' => $photos,
        ]));
    }

    /**
     * @return array{count: int, bytes: int}
     */
    public function estimate(Gallery $gallery, string $variant = 'all'): array
    {
        $query = $this->photosQuery($gallery, $this->normalizeVariant($variant));

        $size = self::sizeFromVariant($variant);

        return [
            'count' => (clone $query)->count(),
            // Eugene fork: sized ZIP variants (all@web, set:15@web) scale the estimate by pixel count
            'bytes' => $size
                ? $this->estimatedSizedBytes((clone $query)->get(['id', 'path', 'raw_path', 'disk', 'size', 'stored_size', 'width', 'height']), $size)
                : $this->estimatedSizeForPhotos((clone $query)->get(['id', 'path', 'raw_path', 'disk', 'size', 'stored_size'])),
        ];
    }

    /**
     * Approximate ZIP size, answered by one aggregate query over the photo
     * rows. The exact size is only known once the ZIP is built and stored on
     * `gallery_archives.size_bytes`, so nothing here may list or stat objects
     * in the bucket: that turned a 221-photo gallery into ~440 S3 HEADs.
     */
    public function estimatedSize(Gallery $gallery, string $variant = 'all'): int
    {
        return (int) $this->photosQuery($gallery, $this->normalizeVariant($variant))
            ->sum(DB::raw($this->estimatedBytesExpression()));
    }

    /**
     * SQL equivalent of `estimatedSizeForPhoto()`. Thumbnails never travel in
     * the ZIP, so a normal image contributes exactly `size` (the processed
     * file). A gallery that keeps the original RAW stores `size` = RAW and
     * `stored_size` = processed + thumbnail + RAW, so the processed part is
     * `stored_size - size`; that includes the thumbnail and therefore
     * overestimates by a few KB per photo, which is fine for an estimate.
     * Videos and PDFs have no thumbnail copy in the ZIP and use `stored_size`.
     */
    protected function estimatedBytesExpression(): string
    {
        $size = 'COALESCE(size, 0)';
        $stored = 'COALESCE(stored_size, 0)';
        $processed = "CASE WHEN {$stored} > {$size} THEN {$stored} - {$size} ELSE {$size} END";
        $notSupported = "LOWER(path) NOT LIKE '%.jpg' AND LOWER(path) NOT LIKE '%.jpeg' AND LOWER(path) NOT LIKE '%.png'"
            ." AND LOWER(path) NOT LIKE '%.tiff' AND LOWER(path) NOT LIKE '%.mp4' AND LOWER(path) NOT LIKE '%.webm'"
            ." AND LOWER(path) NOT LIKE '%.ogg' AND LOWER(path) NOT LIKE '%.pdf'";
        $isImage = "LOWER(path) LIKE '%.jpg' OR LOWER(path) LIKE '%.jpeg' OR LOWER(path) LIKE '%.png' OR LOWER(path) LIKE '%.tiff'";

        return 'CASE'
            ." WHEN {$notSupported} THEN 0"
            ." WHEN ({$isImage}) AND raw_path IS NOT NULL AND raw_path <> '' THEN {$processed}"
            ." WHEN {$isImage} THEN CASE WHEN {$size} > 0 THEN {$size} ELSE {$stored} END"
            ." ELSE CASE WHEN {$stored} > 0 THEN {$stored} ELSE {$size} END"
            .' END';
    }

    /**
     * Estimated ZIP size for the included processed files. RAW files are
     * excluded; RAW-only rows without a processed JPEG are skipped.
     *
     * @param  iterable<int, Photo>  $photos
     */
    /**
     * Eugene fork: render the resized copies for a sized ZIP using several processes
     * (one 33 MP resize keeps a core busy for ~1 s). Small batches so cancellation is
     * noticed and no process gets near the 60 s process timeout. Anything that fails here
     * is simply resized again by the packing loop.
     */
    protected function prerenderSizes(GalleryArchive $archive, string $size): bool
    {
        $ids = $this->photosQuery($archive->gallery, $archive->variant)->orderBy('id')->pluck('id')->all();
        $workers = max(1, (int) config('picstome.gallery_archives.resize_workers', 3));

        foreach (array_chunk($ids, $workers * 12) as $batch) {
            if (! $this->isArchiveStillBuilding($archive)) {
                return false;
            }

            $tasks = [];

            foreach (array_chunk($batch, (int) ceil(count($batch) / $workers)) as $part) {
                $tasks[] = static function () use ($part, $size) {
                    foreach (\App\Models\Photo::query()->whereIn('id', $part)->get() as $photo) {
                        try {
                            app(\App\Services\PhotoSizedDownloadService::class)->resizedPath($photo, $size);
                        } catch (\Throwable) {
                            // the packing loop retries
                        }
                    }

                    return count($part);
                };
            }

            try {
                Concurrency::run($tasks);
            } catch (Throwable $exception) {
                Log::warning('Parallel resize for a sized ZIP failed; packing will resize serially.', [
                    'archive_id' => $archive->id,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        return true;
    }

    /** Eugene fork: images/videos/PDFs in a variant (for the Download tab). */
    public function mediaCounts(Gallery $gallery, string $variant = 'all'): array
    {
        $photos = $this->photosQuery($gallery, $this->normalizeVariant($variant))->get(['id', 'name', 'path']);

        return [
            'images' => $photos->filter->isImage()->count(),
            'videos' => $photos->filter->isVideo()->count(),
            'pdfs' => $photos->filter->isPdf()->count(),
        ];
    }

    /** Eugene fork: rough size of a resized ZIP (pixel ratio x ~0.5 for re-encoding at q90). */
    protected function estimatedSizedBytes(iterable $photos, string $size): int
    {
        $px = PhotoSizedDownloadService::SIZES[$size];
        $total = 0;

        foreach ($photos as $photo) {
            $bytes = $this->estimatedSizeForPhoto($photo);
            $long = max((int) $photo->width, (int) $photo->height);

            $total += ($photo->isImage() && $long > $px)
                ? (int) ($bytes * ($px / $long) ** 2 * 0.5)
                : $bytes;
        }

        return $total;
    }

    public function estimatedSizeForPhotos(iterable $photos): int
    {
        $bytes = 0;

        foreach ($photos as $photo) {
            $bytes += $this->estimatedSizeForPhoto($photo);
        }

        return $bytes;
    }

    protected function estimatedSizeForPhoto(Photo $photo): int
    {
        if (! $photo->isImage() && ! $photo->isVideo() && ! $photo->isPdf()) {
            return 0;
        }

        if ($photo->isImage() && $photo->raw_path) {
            $processedSize = (int) $photo->stored_size - (int) $photo->size;

            return $processedSize > 0 ? $processedSize : (int) $photo->size;
        }

        return (int) ($photo->size ?: $photo->stored_size);
    }

    /**
     * Worst-case disk needed by the parallel download window: the largest
     * supported files that can be ahead of the sequential ZIP writer.
     */
    protected function downloadBufferBytes(Gallery $gallery, string $variant, int $concurrency): int
    {
        if ($concurrency < 2) {
            return 0;
        }

        return (int) $this->photosQuery($gallery, $variant)
            ->get(['id', 'path', 'raw_path', 'disk', 'size', 'stored_size'])
            ->map(fn (Photo $photo): int => $this->estimatedSizeForPhoto($photo))
            ->filter(fn (int $bytes): bool => $bytes > 0)
            ->sortDesc()
            ->take($concurrency)
            ->sum();
    }

    public function build(GalleryArchive $archive): void
    {
        $archive->refresh();

        if (! in_array($archive->status, ['pending', 'building', 'failed'], true) || $archive->isExpired()) {
            return;
        }

        if ($archive->path) {
            DeleteGalleryArchive::dispatch($archive->id, $archive->path, $archive->disk ?: $this->disk());
        }

        $gallery = $archive->gallery;

        if (! $gallery) {
            $this->markFailed($archive, 'The gallery no longer exists.');

            return;
        }

        $archive->update([
            'status' => 'building',
            'started_at' => now(),
            'completed_at' => null,
            'expires_at' => null,
            'failure_reason' => null,
            'path' => null,
            'size_bytes' => null,
            'photos_total' => 0,
            'photos_processed' => 0,
            'photos_skipped' => 0,
            'images_count' => 0,
            'videos_count' => 0,
            'pdfs_count' => 0,
        ]);

        $query = $this->photosQuery($gallery, $archive->variant);
        $archive->update(['photos_total' => $query->count()]);

        $maxSize = (int) config('picstome.gallery_archives.max_size_bytes', 0);
        $estimate = $this->estimate($gallery, $archive->variant);

        if ($maxSize > 0 && $estimate['bytes'] > $maxSize) {
            $this->markFailed($archive, 'The gallery is larger than the configured archive limit.');

            return;
        }

        $tempDirectory = $this->temporaryDirectory();

        if ($tempDirectory === null) {
            $this->markFailed($archive, 'Could not create the temporary archive directory.');

            return;
        }

        $freeSpace = @disk_free_space($tempDirectory);
        $concurrency = $this->downloadConcurrency();
        $downloadBuffer = $this->downloadBufferBytes($gallery, $archive->variant, $concurrency);
        $requiredSpace = (int) ceil($estimate['bytes'] * 1.05) + $downloadBuffer;

        if ($freeSpace !== false && $requiredSpace > 0 && $requiredSpace > $freeSpace * 0.9) {
            Log::warning('Not enough free disk space to build the gallery archive.', [
                'archive_id' => $archive->id,
                'free_bytes' => $freeSpace,
                'zip_estimate_bytes' => $estimate['bytes'],
                'download_buffer_bytes' => $downloadBuffer,
                'required_bytes' => $requiredSpace,
                'concurrency' => $concurrency,
            ]);

            $this->markFailed($archive, 'Not enough free disk space to build the gallery ZIP.');

            return;
        }

        $tempPath = tempnam($tempDirectory, 'gallery-archive-');

        if ($tempPath === false) {
            $this->markFailed($archive, 'Could not create a temporary archive file.');

            return;
        }

        $uploadedPath = null;

        try {
            $counts = $this->createZipFile($archive, $tempPath);

            if ($counts === null) {
                return; // Invalidated while building.
            }

            $fresh = GalleryArchive::find($archive->id);

            if (! $fresh || $fresh->status !== 'building') {
                return;
            }

            $archive = $fresh;
            $path = $this->archivePath($archive);
            $target = $archive->disk ?: $this->disk(); // Eugene fork: chosen per gallery (diskFor)
            $uploadedPath = $path;

            Storage::disk($target)->putFileAs(
                dirname($path),
                new File($tempPath),
                basename($path),
                ['mimetype' => 'application/zip'],
            );

            $fresh = GalleryArchive::find($archive->id);

            if (! $fresh || $fresh->status !== 'building') {
                Storage::disk($target)->delete($path);

                return;
            }

            $updated = GalleryArchive::query()
                ->whereKey($fresh->id)
                ->where('status', 'building')
                ->update([
                    'status' => 'ready',
                    'disk' => $target,
                    'path' => $path,
                    'size_bytes' => filesize($tempPath) ?: null,
                    'photos_processed' => $counts['images'] + $counts['videos'] + $counts['pdfs'],
                    'photos_skipped' => $counts['skipped'],
                    'images_count' => $counts['images'],
                    'videos_count' => $counts['videos'],
                    'pdfs_count' => $counts['pdfs'],
                    'completed_at' => now(),
                    'expires_at' => now()->addDays($this->ttlDays()),
                    'failure_reason' => null,
                ]);

            if ($updated === 0) {
                Storage::disk($target)->delete($path);
            } else {
                // Never let cleanup of old ZIPs reach the catch below, which deletes this new one.
                try {
                    $this->retireOutdated($fresh);
                } catch (Throwable $exception) {
                    report($exception);
                }
            }
        } catch (Throwable $exception) {
            if ($uploadedPath) {
                Storage::disk($target)->delete($uploadedPath);
            }

            $fresh = GalleryArchive::find($archive->id);

            if ($fresh && $fresh->status === 'building') {
                GalleryArchive::query()
                    ->whereKey($fresh->id)
                    ->where('status', 'building')
                    ->update([
                        'status' => 'pending',
                        'failure_reason' => Str::limit($exception->getMessage(), 500),
                    ]);
            }

            throw $exception;
        } finally {
            @unlink($tempPath);
        }
    }

    protected function temporaryDirectory(): ?string
    {
        $directory = (string) config('picstome.gallery_archives.temp_path', '');

        if ($directory === '') {
            $directory = sys_get_temp_dir();
        }

        if (! is_dir($directory) && ! @mkdir($directory, 0755, true) && ! is_dir($directory)) {
            Log::warning('Gallery archive temporary directory could not be created.', [
                'path' => $directory,
            ]);

            return null;
        }

        return $directory;
    }

    public function temporaryUrl(GalleryArchive $archive): string
    {
        $disk = Storage::disk($archive->disk ?: $this->disk());

        return $disk->temporaryUrl($archive->path, now()->addMinutes($this->urlTtlMinutes()), [
            'ResponseContentType' => 'application/zip',
            'ResponseContentDisposition' => $this->contentDisposition($archive->filename),
        ]);
    }

    public function delete(GalleryArchive $archive, bool $deleteNow = false): bool
    {
        if ($archive->path) {
            if ($deleteNow) {
                if (! $this->deleteObject($archive)) {
                    return false;
                }
            } else {
                DeleteGalleryArchive::dispatch($archive->id, $archive->path, $archive->disk ?: $this->disk());
            }
        }

        $archive->delete();

        return true;
    }

    /**
     * Eugene fork: once a new ZIP is ready, older ready ZIPs of the same gallery and variant are
     * outdated (nothing serves them: lookups go by the current fingerprint). Retire them; the file
     * is deleted after the download-link lifetime, so a client mid-download of the old one finishes.
     */
    public function retireOutdated(GalleryArchive $current): int
    {
        $outdated = GalleryArchive::query()
            ->where('gallery_id', $current->gallery_id)
            ->where('variant', $current->variant)
            ->whereKeyNot($current->id)
            ->where('fingerprint', '!=', $current->fingerprint)
            ->where('status', 'ready')
            ->get();

        foreach ($outdated as $archive) {
            try {
                $archive->update(['status' => 'expired', 'expires_at' => now(), 'superseded_at' => now()]);

                if ($archive->path) {
                    DeleteGalleryArchive::dispatch($archive->id, $archive->path, $archive->disk ?: $this->disk())
                        ->delay(now()->addMinutes($this->urlTtlMinutes() + 5));
                    $archive->updateQuietly(['path' => null]);
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return $outdated->count();
    }

    public function expire(GalleryArchive $archive, bool $deleteNow = false): void
    {
        $archive->update([
            'status' => 'expired',
            'expires_at' => now(),
            'superseded_at' => $archive->superseded_at ?? now(),
        ]);

        if (! $archive->path) {
            return;
        }

        if ($deleteNow) {
            if (! $this->deleteObject($archive)) {
                DeleteGalleryArchive::dispatch($archive->id, $archive->path, $archive->disk ?: $this->disk());
            }

            return;
        }

        DeleteGalleryArchive::dispatch($archive->id, $archive->path, $archive->disk ?: $this->disk());
        $archive->updateQuietly(['path' => null]);
    }

    /**
     * @param  array<int, string>  $variants
     */
    public function invalidate(Gallery $gallery, array $variants = ['all']): void
    {
        // Eugene fork: anything that invalidates "all" also invalidates the per-set ZIPs.
        $includeSets = in_array('all', $variants, true);
        $variants = array_values(array_intersect($variants, self::VARIANTS));

        if ($variants === []) {
            return;
        }

        $archives = $gallery->archives()
            ->where(function ($query) use ($variants, $includeSets) {
                $query->whereIn('variant', $variants);

                foreach ($variants as $variant) {
                    $query->orWhere('variant', 'like', $variant.'@%'); // sized ZIPs
                }

                if ($includeSets) {
                    $query->orWhere('variant', 'like', 'set:%');
                }
            })
            ->whereIn('status', ['pending', 'building', 'ready'])
            ->get();

        foreach ($archives as $archive) {
            try {
                $this->expire($archive);
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }

    public function deleteForGallery(Gallery $gallery): void
    {
        $archives = $gallery->archives()->get();

        foreach ($archives as $archive) {
            try {
                if ($archive->path) {
                    DeleteGalleryArchive::dispatch($archive->id, $archive->path, $archive->disk ?: $this->disk());
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }

    public function archivePath(GalleryArchive $archive): string
    {
        return "teams/{$archive->team_id}/galleries/{$archive->gallery->ulid}/archives/{$archive->ulid}.zip";
    }

    public function filename(Gallery $gallery, string $variant = 'all'): string
    {
        $base = Str::slug($gallery->name) ?: 'gallery-'.$gallery->ulid;
        [$baseVariant, $size] = self::splitVariant($variant);
        $suffix = $size ? '-'.$size : '';

        if ($setId = self::setIdFromVariant($baseVariant)) {
            $setName = $gallery->sets()->whereKey($setId)->value('name');

            return $base.'-'.(Str::slug((string) $setName) ?: 'set-'.$setId).$suffix.'.zip';
        }

        return $base.($baseVariant === 'favorites' ? '-favorites' : '').$suffix.'.zip';
    }

    /**
     * @param  array<int, string>  $usedNames
     */
    protected function addPhotoToZip(ZipStream $zip, Photo $photo, array &$usedNames, ?string $size = null): string
    {
        if ($photo->isVideo()) {
            $type = 'video';
            $entryName = $photo->name;
        } elseif ($photo->isPdf()) {
            $type = 'pdf';
            $entryName = $photo->name;
        } elseif ($photo->isImage()) {
            $type = 'image';
            $entryName = $this->imageEntryName($photo);
        } else {
            // RAW-only rows are skipped: the processed JPEG is expected on path.
            return 'skipped';
        }

        $entryName = $this->uniqueEntryName($entryName, $usedNames);
        $stream = null;

        // Eugene fork: sized ZIPs use the resized copy (photos already small enough stay original).
        if ($size && $type === 'image') {
            try {
                if ($resized = app(PhotoSizedDownloadService::class)->resizedPath($photo, $size)) {
                    $zip->addFileFromPath($entryName, $resized);

                    return $type;
                }
            } catch (Throwable $exception) {
                Log::warning('Gallery archive could not resize a photo; using the original.', [
                    'photo_id' => $photo->id,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        try {
            $stream = Storage::disk(LocalImageService::sourceDisk($photo->diskOrDefault()))->readStream($photo->path); // Eugene fork: home copy

            if (! is_resource($stream)) {
                return 'skipped';
            }

            $zip->addFileFromStream($entryName, $stream);
        } catch (Throwable $exception) {
            Log::warning('Gallery archive skipped an unreadable file.', [
                'photo_id' => $photo->id,
                'path' => $photo->path,
                'error' => $exception->getMessage(),
            ]);

            return 'skipped';
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        return $type;
    }

    /**
     * @return array{images: int, videos: int, pdfs: int, skipped: int}|null
     */
    protected function createZipFile(GalleryArchive $archive, string $tempPath): ?array
    {
        $stream = fopen($tempPath, 'wb');

        if ($stream === false) {
            throw new \RuntimeException('Could not open the temporary archive file.');
        }

        $zip = null;
        $finished = false;
        $usedNames = [];
        $counts = ['images' => 0, 'videos' => 0, 'pdfs' => 0, 'skipped' => 0];

        try {
            $zip = new ZipStream(
                outputStream: $stream,
                defaultCompressionMethod: CompressionMethod::STORE,
                sendHttpHeaders: false,
                outputName: $archive->filename,
            );

            $entries = $this->archiveEntries($archive);

            if (! self::sizeFromVariant($archive->variant) && $this->canDownloadInParallel($entries)) {
                $counts['skipped'] = max(0, (int) $archive->photos_total - count($entries));
                $completed = $this->addEntriesInParallel(
                    $zip,
                    $entries,
                    $archive,
                    $usedNames,
                    $counts,
                    dirname($tempPath),
                );
            } else {
                $completed = $this->addEntriesSequentially($zip, $archive, $usedNames, $counts);
            }

            if (! $completed) {
                return null;
            }

            $zip->finish();
            $finished = true;

            $archive->updateQuietly([
                'photos_processed' => $counts['images'] + $counts['videos'] + $counts['pdfs'],
                'photos_skipped' => $counts['skipped'],
                'images_count' => $counts['images'],
                'videos_count' => $counts['videos'],
                'pdfs_count' => $counts['pdfs'],
            ]);

            return $counts;
        } finally {
            if ($zip && ! $finished) {
                // Do not write a central directory for a cancelled/partial archive.
                unset($zip);
            }

            fclose($stream);
        }
    }

    /**
     * @param  array<int, string>  $usedNames
     * @param  array{images: int, videos: int, pdfs: int, skipped: int}  $counts
     */
    protected function addEntriesSequentially(ZipStream $zip, GalleryArchive $archive, array &$usedNames, array &$counts): bool
    {
        // Eugene fork: sized ZIPs - resize in parallel processes first; the loop below then just packs.
        if (($size = self::sizeFromVariant($archive->variant)) && ! $this->prerenderSizes($archive, $size)) {
            return false;
        }

        // Eugene fork: lazyById (finished chunk queries) instead of cursor(): an open SQLite read
        // can't upgrade to the progress writes below while another queue worker is writing.
        $photos = $this->photosQuery($archive->gallery, $archive->variant)->lazyById(200);
        $index = 0;
        $updatedAt = microtime(true);

        foreach ($photos as $photo) {
            $index++;

            if ($index % 25 === 1 && ! $this->isArchiveStillBuilding($archive)) {
                return false;
            }

            $result = $this->addPhotoToZip($zip, $photo, $usedNames, self::sizeFromVariant($archive->variant));

            if ($result === 'skipped') {
                $counts['skipped']++;
            } else {
                $counts[$result === 'image' ? 'images' : ($result === 'video' ? 'videos' : 'pdfs')]++;
            }

            if ($index % 25 === 0 || microtime(true) - $updatedAt >= 2) {
                $archive->updateQuietly([
                    'photos_processed' => $counts['images'] + $counts['videos'] + $counts['pdfs'],
                    'photos_skipped' => $counts['skipped'],
                    'images_count' => $counts['images'],
                    'videos_count' => $counts['videos'],
                    'pdfs_count' => $counts['pdfs'],
                ]);
                $updatedAt = microtime(true);
            }
        }

        return true;
    }

    /**
     * Download S3 files concurrently while writing the ZIP in its original
     * order. At most `download_concurrency` files are kept ahead of the ZIP
     * writer, so disk usage stays bounded.
     *
     * @param  array<int, array{photo: Photo, type: 'image'|'video'|'pdf', name: string}>  $entries
     * @param  array<int, string>  $usedNames
     * @param  array{images: int, videos: int, pdfs: int, skipped: int}  $counts
     */
    protected function addEntriesInParallel(
        ZipStream $zip,
        array $entries,
        GalleryArchive $archive,
        array &$usedNames,
        array &$counts,
        string $tempDirectory,
    ): bool {
        $total = count($entries);

        if ($total === 0) {
            return true;
        }

        $concurrency = min($this->downloadConcurrency(), $total);
        $multi = curl_multi_init();
        $active = [];
        $completed = [];
        $failed = [];
        $nextToStart = 0;
        $nextToWrite = 0;
        $advanced = 0;
        $updatedAt = microtime(true);
        $startedAt = microtime(true);

        $write = function (int $index, string $path) use ($zip, $entries, &$usedNames, &$counts, $archive, &$updatedAt, &$advanced): bool {
            $entry = $entries[$index];
            $entryName = $this->uniqueEntryName($entry['name'], $usedNames);
            $stream = @fopen($path, 'rb');

            if ($stream === false) {
                $counts['skipped']++;
            } else {
                try {
                    $zip->addFileFromStream($entryName, $stream);
                    $counts[$entry['type'] === 'image' ? 'images' : ($entry['type'] === 'video' ? 'videos' : 'pdfs')]++;
                } catch (Throwable $exception) {
                    $counts['skipped']++;
                    Log::warning('Gallery archive skipped an unreadable downloaded file.', [
                        'photo_id' => $entry['photo']->id,
                        'path' => $entry['photo']->path,
                        'error' => $exception->getMessage(),
                    ]);
                } finally {
                    fclose($stream);
                }
            }

            @unlink($path);
            $advanced++;

            if ($advanced % 25 === 0 || microtime(true) - $updatedAt >= 2) {
                $archive->updateQuietly([
                    'photos_processed' => $counts['images'] + $counts['videos'] + $counts['pdfs'],
                    'photos_skipped' => $counts['skipped'],
                    'images_count' => $counts['images'],
                    'videos_count' => $counts['videos'],
                    'pdfs_count' => $counts['pdfs'],
                ]);
                $updatedAt = microtime(true);
            }

            return $advanced % 25 !== 0 || $this->isArchiveStillBuilding($archive);
        };

        $start = function (int $index) use ($entries, $multi, $tempDirectory, &$active, &$failed): void {
            $entry = $entries[$index];
            $photo = $entry['photo'];

            try {
                $url = Storage::disk(LocalImageService::sourceDisk($photo->diskOrDefault()))->temporaryUrl( // Eugene fork: home copy
                    $photo->path,
                    now()->addHours(6),
                );
            } catch (Throwable $exception) {
                $failed[$index] = true;
                Log::warning('Gallery archive could not create a download URL.', [
                    'photo_id' => $photo->id,
                    'path' => $photo->path,
                    'error' => $exception->getMessage(),
                ]);

                return;
            }

            $path = tempnam($tempDirectory, 'gallery-archive-download-');

            if ($path === false) {
                $failed[$index] = true;

                return;
            }

            $file = @fopen($path, 'wb');

            if ($file === false) {
                @unlink($path);
                $failed[$index] = true;

                return;
            }

            $handle = curl_init($url);

            if ($handle === false) {
                fclose($file);
                @unlink($path);
                $failed[$index] = true;

                return;
            }

            curl_setopt_array($handle, [
                CURLOPT_FILE => $file,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_CONNECTTIMEOUT => 30,
                CURLOPT_TIMEOUT => max(60, (int) config('picstome.gallery_archives.timeout', 3600)),
            ]);

            if (curl_multi_add_handle($multi, $handle) !== CURLM_OK) {
                curl_close($handle);
                fclose($file);
                @unlink($path);
                $failed[$index] = true;

                return;
            }

            $active[spl_object_id($handle)] = [
                'handle' => $handle,
                'file' => $file,
                'path' => $path,
                'index' => $index,
            ];
        };

        $cleanup = function () use (&$active, &$completed, $multi): void {
            foreach ($active as $item) {
                curl_multi_remove_handle($multi, $item['handle']);
                curl_close($item['handle']);
                fclose($item['file']);
                @unlink($item['path']);
            }

            foreach ($completed as $path) {
                @unlink($path);
            }

            $active = [];
            $completed = [];
            curl_multi_close($multi);
        };

        try {
            while ($nextToWrite < $total) {
                while ($nextToStart < $total && $nextToStart < $nextToWrite + $concurrency) {
                    $start($nextToStart);
                    $nextToStart++;
                }

                while ($nextToWrite < $total && isset($failed[$nextToWrite])) {
                    unset($failed[$nextToWrite]);
                    $counts['skipped']++;
                    $advanced++;
                    $nextToWrite++;

                    if ($advanced % 25 === 0 && ! $this->isArchiveStillBuilding($archive)) {
                        return false;
                    }
                }

                if ($nextToWrite >= $total) {
                    break;
                }

                if ($active === []) {
                    break;
                }

                $status = curl_multi_exec($multi, $running);

                if ($status === CURLM_CALL_MULTI_PERFORM) {
                    continue;
                }

                if ($status !== CURLM_OK) {
                    throw new \RuntimeException('The S3 download pool failed.');
                }

                if ($running > 0 && curl_multi_select($multi, 1.0) === -1) {
                    usleep(1000);
                }

                while ($info = curl_multi_info_read($multi)) {
                    $handle = $info['handle'];
                    $id = spl_object_id($handle);
                    $item = $active[$id] ?? null;

                    if ($item === null) {
                        curl_multi_remove_handle($multi, $handle);
                        curl_close($handle);

                        continue;
                    }

                    $httpCode = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
                    $error = curl_error($handle);

                    curl_multi_remove_handle($multi, $handle);
                    curl_close($handle);
                    fclose($item['file']);
                    unset($active[$id]);

                    if ($httpCode === 200) {
                        $completed[$item['index']] = $item['path'];
                    } else {
                        @unlink($item['path']);
                        $failed[$item['index']] = true;
                        Log::warning('Gallery archive could not download a file.', [
                            'photo_id' => $entries[$item['index']]['photo']->id,
                            'path' => $entries[$item['index']]['photo']->path,
                            'http_status' => $httpCode,
                            'error' => $error,
                        ]);
                    }
                }

                while (isset($completed[$nextToWrite])) {
                    $path = $completed[$nextToWrite];
                    unset($completed[$nextToWrite]);

                    if (! $write($nextToWrite, $path)) {
                        return false;
                    }

                    $nextToWrite++;
                }
            }

            Log::info('Gallery archive parallel download completed.', [
                'archive_id' => $archive->id,
                'concurrency' => $concurrency,
                'files' => $total,
                'skipped' => $counts['skipped'],
                'duration_seconds' => round(microtime(true) - $startedAt, 2),
            ]);

            return $nextToWrite >= $total;
        } finally {
            $cleanup();
        }
    }

    /**
     * @return array<int, array{photo: Photo, type: 'image'|'video'|'pdf', name: string}>
     */
    protected function archiveEntries(GalleryArchive $archive): array
    {
        $entries = [];

        foreach ($this->photosQuery($archive->gallery, $archive->variant)->orderBy('id')->cursor() as $photo) {
            if ($photo->isVideo()) {
                $type = 'video';
                $name = $photo->name;
            } elseif ($photo->isPdf()) {
                $type = 'pdf';
                $name = $photo->name;
            } elseif ($photo->isImage()) {
                $type = 'image';
                $name = $this->imageEntryName($photo);
            } else {
                continue;
            }

            $entries[] = ['photo' => $photo, 'type' => $type, 'name' => $name];
        }

        return $entries;
    }

    /**
     * @param  array<int, array{photo: Photo, type: 'image'|'video'|'pdf', name: string}>  $entries
     */
    protected function canDownloadInParallel(array $entries): bool
    {
        if (count($entries) < 2 || $this->downloadConcurrency() < 2 || ! function_exists('curl_multi_init')) {
            return false;
        }

        foreach ($entries as $entry) {
            if (! (Storage::disk($entry['photo']->diskOrDefault())->getAdapter() instanceof AwsS3V3Adapter)) {
                return false;
            }
        }

        return true;
    }

    protected function downloadConcurrency(): int
    {
        return max(1, min(20, (int) config('picstome.gallery_archives.download_concurrency', 5)));
    }

    protected function isArchiveStillBuilding(GalleryArchive $archive): bool
    {
        return GalleryArchive::whereKey($archive->id)->value('status') === 'building';
    }

    protected function imageEntryName(Photo $photo): string
    {
        $extension = strtolower(pathinfo($photo->path, PATHINFO_EXTENSION));

        if ($photo->raw_path && in_array($extension, ['jpg', 'jpeg'], true)) {
            return $photo->downloadFileName();
        }

        return $photo->name;
    }

    /**
     * @param  array<int, string>  $usedNames
     */
    protected function uniqueEntryName(string $name, array &$usedNames): string
    {
        $name = basename(str_replace('\\', '/', $name)) ?: 'file';
        $candidate = $name;
        $counter = 1;
        $pathInfo = pathinfo($name);
        $extension = isset($pathInfo['extension']) ? '.'.$pathInfo['extension'] : '';
        $base = $pathInfo['filename'] ?? 'file';

        while (in_array(mb_strtolower($candidate), $usedNames, true)) {
            $candidate = $base.' ('.$counter.')'.$extension;
            $counter++;
        }

        $usedNames[] = mb_strtolower($candidate);

        return $candidate;
    }

    protected function photosQuery(Gallery $gallery, string $variant): HasMany
    {
        [$base] = self::splitVariant($variant);

        // Eugene fork: "set:<id>" = one gallery set
        // Archived photos are never shipped: the customer ZIP is exactly the
        // selection the photographer wants them to see.
        if ($setId = self::setIdFromVariant($base)) {
            return $gallery->photos()->where('gallery_set_id', $setId)->ready()->notArchived();
        }

        return ($base === 'favorites' ? $gallery->favorites() : $gallery->photos())->ready()->notArchived();
    }

    protected function normalizeVariant(string $variant): string
    {
        return self::cleanVariant($variant);
    }

    /**
     * Eugene fork: variants are "all", "favorites" or "set:<id>", optionally with a
     * download size suffix: "all@web", "set:15@web" (sizes from PhotoSizedDownloadService).
     */
    public static function cleanVariant(?string $variant): string
    {
        [$base, $size] = self::splitVariant($variant);
        $base = self::setIdFromVariant($base) ? $base : ($base === 'favorites' ? 'favorites' : 'all');

        return $size ? $base.'@'.$size : $base;
    }

    /** @return array{0: string, 1: ?string} [base variant, size or null] */
    public static function splitVariant(?string $variant): array
    {
        $variant = (string) $variant;

        if (preg_match('/^(.+)@([a-z]+)$/', $variant, $m) && isset(PhotoSizedDownloadService::SIZES[$m[2]])) {
            return [$m[1], $m[2]];
        }

        return [$variant, null];
    }

    /** Eugene fork: the set id in a "set:<id>[@size]" variant, or null. */
    public static function setIdFromVariant(?string $variant): ?int
    {
        [$base] = self::splitVariant($variant);

        return $base !== '' && preg_match('/^set:(\d{1,15})$/', $base, $m) ? (int) $m[1] : null;
    }

    public static function sizeFromVariant(?string $variant): ?string
    {
        return self::splitVariant($variant)[1];
    }

    protected function isStale(GalleryArchive $archive): bool
    {
        $timeout = max(60, (int) config('picstome.gallery_archives.timeout', 3600));
        $threshold = now()->subSeconds($timeout + 300);

        if ($archive->isBuilding()) {
            return $archive->started_at !== null && $archive->started_at->lt($threshold);
        }

        return $archive->created_at !== null && $archive->created_at->lt($threshold);
    }

    /**
     * @return array<string, mixed>
     */
    protected function resetAttributes(Gallery $gallery, string $variant, ?User $user): array
    {
        return [
            'status' => 'pending',
            'disk' => $this->diskFor($gallery),
            'filename' => $this->filename($gallery, $variant),
            'path' => null,
            'size_bytes' => null,
            'photos_total' => 0,
            'photos_processed' => 0,
            'photos_skipped' => 0,
            'images_count' => 0,
            'videos_count' => 0,
            'pdfs_count' => 0,
            'requested_by' => $user?->id,
            'started_at' => null,
            'completed_at' => null,
            'expires_at' => null,
            'superseded_at' => null,
            'storage_deleted_at' => null,
            'failure_reason' => null,
        ];
    }

    protected function dispatchBuild(GalleryArchive $archive): void
    {
        BuildGalleryArchive::dispatch($archive->id)
            ->onQueue((string) config('picstome.gallery_archives.queue', 'default'));
    }

    protected function markFailed(GalleryArchive $archive, string $reason): void
    {
        GalleryArchive::query()
            ->whereKey($archive->id)
            ->whereIn('status', ['pending', 'building'])
            ->update([
                'status' => 'failed',
                'failure_reason' => $reason,
                'completed_at' => now(),
            ]);
    }

    protected function deleteObject(GalleryArchive $archive): bool
    {
        if (! $archive->path) {
            return true;
        }

        $disk = Storage::disk($archive->disk ?: $this->disk());
        $path = $archive->path;
        $deleted = false;

        try {
            $deleted = ! $disk->exists($path) || $disk->delete($path);
        } catch (Throwable $exception) {
            report($exception);
        }

        if ($deleted) {
            $archive->updateQuietly([
                'path' => null,
                'storage_deleted_at' => now(),
            ]);
        }

        return $deleted;
    }

    protected function contentDisposition(string $filename): string
    {
        $fallback = preg_replace('/[^\x20-\x7E]/', '', Str::ascii($filename)) ?: 'download.zip';

        return HeaderUtils::makeDisposition(
            HeaderUtils::DISPOSITION_ATTACHMENT,
            $filename,
            $fallback,
        );
    }
}
