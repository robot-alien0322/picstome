<?php

// Eugene fork: R2 tiering (galleries:tier). Garage ("s3") keeps everything; R2 holds active galleries.

use App\Models\Gallery;
use App\Models\GalleryActivity;
use App\Models\Photo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['fork.r2_tiering.enabled' => true]);
    Storage::fake('s3');
    Storage::fake('r2');
});

function tierPhoto(Gallery $gallery, string $name, array $attrs = []): Photo
{
    $path = "galleries/{$gallery->id}/{$name}";
    Storage::disk('s3')->put($path, str_repeat('x', 2048));
    Storage::disk('s3')->put("{$path}.thumb.webp", 'thumb');

    return Photo::factory()->for($gallery)->create(array_merge([
        'name' => $name, 'path' => $path, 'thumb_path' => "{$path}.thumb.webp",
        'disk' => 's3', 'size' => 2048, 'stored_size' => 2048, 'uploaded_at' => now()->subDay(),
    ], $attrs));
}

it('copies photos to R2, keeps the home copy, and moves them back', function () {
    $gallery = Gallery::factory()->create();
    $photo = tierPhoto($gallery, 'a.jpg');
    $updated = $photo->fresh()->updated_at;

    $this->artisan('galleries:tier', ['gallery' => [$gallery->id], '--to' => 'r2'])->assertSuccessful();

    expect($photo->fresh()->disk)->toBe('r2')
        ->and($photo->fresh()->updated_at->equalTo($updated))->toBeTrue();
    Storage::disk('r2')->assertExists($photo->path);
    Storage::disk('r2')->assertMissing($photo->thumb_path);
    Storage::disk('s3')->assertExists([$photo->path, $photo->thumb_path]);

    $this->artisan('galleries:tier', ['gallery' => [$gallery->id], '--to' => 'home'])->assertSuccessful();

    expect($photo->fresh()->disk)->toBe('s3');
    Storage::disk('r2')->assertMissing($photo->path);
    Storage::disk('s3')->assertExists([$photo->path, $photo->thumb_path]);
});

it('cleans up a thumbnail left on R2 when a gallery comes home', function () {
    $gallery = Gallery::factory()->create();
    $photo = tierPhoto($gallery, 'a.jpg', ['disk' => 'r2']);
    Storage::disk('r2')->put($photo->path, str_repeat('x', 2048));
    Storage::disk('r2')->put($photo->thumb_path, 'thumb');

    $this->artisan('galleries:tier', ['gallery' => [$gallery->id], '--to' => 'home'])->assertSuccessful();

    Storage::disk('r2')->assertMissing([$photo->path, $photo->thumb_path]);
    Storage::disk('s3')->assertExists($photo->thumb_path);
});

it('leaves videos and photos still processing at home', function () {
    $gallery = Gallery::factory()->create();
    $video = tierPhoto($gallery, 'clip.mp4');
    $pending = tierPhoto($gallery, 'b.jpg', ['status' => 'pending']);

    $this->artisan('galleries:tier', ['gallery' => [$gallery->id], '--to' => 'r2'])->assertSuccessful();

    expect($video->fresh()->disk)->toBe('s3')->and($pending->fresh()->disk)->toBe('s3');
});

it('auto: sends active quiet galleries to R2 and quiet old ones home', function () {
    $fresh = Gallery::factory()->create();
    $a = tierPhoto($fresh, 'a.jpg');

    $uploading = Gallery::factory()->create();
    $b = tierPhoto($uploading, 'b.jpg', ['uploaded_at' => now()]);

    $old = Gallery::factory()->create(['created_at' => now()->subDays(200)]);
    $c = tierPhoto($old, 'c.jpg', ['disk' => 'r2']);
    Storage::disk('r2')->put($c->path, str_repeat('x', 2048));

    $oldButVisited = Gallery::factory()->create(['created_at' => now()->subDays(200)]);
    $d = tierPhoto($oldButVisited, 'd.jpg', ['disk' => 'r2']);
    GalleryActivity::create(['gallery_id' => $oldButVisited->id, 'type' => 'visit']);

    $this->artisan('galleries:tier', ['--auto' => true])->assertSuccessful();

    expect($a->fresh()->disk)->toBe('r2')
        ->and($b->fresh()->disk)->toBe('s3')
        ->and($c->fresh()->disk)->toBe('s3')
        ->and($d->fresh()->disk)->toBe('r2');
    Storage::disk('r2')->assertMissing($c->path);
});

it('does nothing on auto when tiering is off', function () {
    config(['fork.r2_tiering.enabled' => false]);
    $a = tierPhoto(Gallery::factory()->create(), 'a.jpg');

    $this->artisan('galleries:tier', ['--auto' => true])->assertSuccessful();

    expect($a->fresh()->disk)->toBe('s3');
});

it('deleting a photo on R2 also removes its home copy', function () {
    $gallery = Gallery::factory()->create();
    $photo = tierPhoto($gallery, 'a.jpg');
    $this->artisan('galleries:tier', ['gallery' => [$gallery->id], '--to' => 'r2'])->assertSuccessful();

    $photo->fresh()->deleteFromDisk()->delete();

    Storage::disk('r2')->assertMissing($photo->path);
    Storage::disk('s3')->assertMissing($photo->path);
});

it('renders R2 photos from the home copy and shares its image cache', function () {
    expect(\App\Services\LocalImageService::sourceDisk('r2'))->toBe('s3')
        ->and(\App\Services\LocalImageService::sourceDisk('s3'))->toBe('s3')
        ->and(\App\Services\LocalImageService::sourceDisk('public'))->toBe('public');
});

it('heals files deleted from R2: photos are copied up again, lost ZIPs get rebuilt', function () {
    $gallery = Gallery::factory()->create();
    $photo = tierPhoto($gallery, 'a.jpg');
    $this->artisan('galleries:tier', ['gallery' => [$gallery->id], '--to' => 'r2'])->assertSuccessful();

    $zipPath = "galleries/{$gallery->id}/archives/x.zip";
    Storage::disk('r2')->put($zipPath, 'zip');
    $zip = \App\Models\GalleryArchive::factory()->create([
        'gallery_id' => $gallery->id, 'team_id' => $gallery->team_id, 'status' => 'ready',
        'disk' => 'r2', 'path' => $zipPath, 'expires_at' => now()->addDays(90),
    ]);

    // Someone deletes everything in the Cloudflare dashboard
    Storage::disk('r2')->delete([$photo->path, $zipPath]);

    $this->artisan('galleries:tier', ['--check' => true])->assertSuccessful();

    Storage::disk('r2')->assertExists($photo->path);
    expect($photo->fresh()->disk)->toBe('r2')
        ->and($zip->fresh()->status)->toBe('expired')
        ->and($zip->fresh()->isReady())->toBeFalse();
});

it('reports a photo missing from both R2 and home', function () {
    $gallery = Gallery::factory()->create();
    $photo = tierPhoto($gallery, 'a.jpg');
    $this->artisan('galleries:tier', ['gallery' => [$gallery->id], '--to' => 'r2'])->assertSuccessful();
    Storage::disk('r2')->delete($photo->path);
    Storage::disk('s3')->delete($photo->path);

    $this->artisan('galleries:tier', ['--check' => true])->assertFailed();
});

it('keeps a gallery home until a client visits again', function () {
    $gallery = Gallery::factory()->create();
    $photo = tierPhoto($gallery, 'a.jpg', ['disk' => 'r2']);
    Storage::disk('r2')->put($photo->path, str_repeat('x', 2048));

    $this->artisan('galleries:tier', ['gallery' => [$gallery->id], '--to' => 'home', '--keep-home' => true])->assertSuccessful();
    expect($photo->fresh()->disk)->toBe('s3')->and($gallery->fresh()->r2_keep_home_at)->not->toBeNull();

    // Still new (inside the active window), but kept home
    $this->artisan('galleries:tier', ['--auto' => true])->assertSuccessful();
    expect($photo->fresh()->disk)->toBe('s3');

    // A client shows up: pin cleared, back up to R2
    $this->travel(5)->minutes();
    GalleryActivity::create(['gallery_id' => $gallery->id, 'type' => 'visit']);
    $this->artisan('galleries:tier', ['--auto' => true])->assertSuccessful();
    expect($photo->fresh()->disk)->toBe('r2')->and($gallery->fresh()->r2_keep_home_at)->toBeNull();
});

it('sending a gallery to R2 by hand clears keep-home', function () {
    $gallery = Gallery::factory()->create(['r2_keep_home_at' => now()]);
    tierPhoto($gallery, 'a.jpg');

    $this->artisan('galleries:tier', ['gallery' => [$gallery->id], '--to' => 'r2'])->assertSuccessful();

    expect($gallery->fresh()->r2_keep_home_at)->toBeNull();
});

it('brings the gallery ZIPs home from R2 too', function () {
    $gallery = Gallery::factory()->create();
    $photo = tierPhoto($gallery, 'a.jpg', ['disk' => 'r2']);
    Storage::disk('r2')->put($photo->path, str_repeat('x', 2048));
    $zipPath = "galleries/{$gallery->id}/archives/x.zip";
    Storage::disk('r2')->put($zipPath, 'zip');
    $zip = \App\Models\GalleryArchive::factory()->create([
        'gallery_id' => $gallery->id, 'team_id' => $gallery->team_id, 'status' => 'ready',
        'disk' => 'r2', 'path' => $zipPath, 'expires_at' => now()->addDays(90),
    ]);

    $this->artisan('galleries:tier', ['gallery' => [$gallery->id], '--to' => 'home'])->assertSuccessful();

    expect($zip->fresh()->disk)->toBe('s3');
    Storage::disk('s3')->assertExists($zipPath);
    Storage::disk('r2')->assertMissing($zipPath);
});

it('builds ZIPs of kept-home galleries at home', function () {
    config(['picstome.gallery_archives.disk' => 'r2']);
    $service = app(\App\Services\GalleryArchiveService::class);

    expect($service->diskFor(Gallery::factory()->create()))->toBe('r2')
        ->and($service->diskFor(Gallery::factory()->create(['r2_keep_home_at' => now()])))->toBe('s3');
});

it('moving survives a ZIP rebuild that started meanwhile, and drops the duplicate', function () {
    $gallery = Gallery::factory()->create();
    $photo = tierPhoto($gallery, 'a.jpg', ['disk' => 'r2']);
    Storage::disk('r2')->put($photo->path, str_repeat('x', 2048));
    $service = app(\App\Services\GalleryArchiveService::class);

    // Fingerprint the gallery will have once home
    \Illuminate\Support\Facades\DB::table('photos')->where('id', $photo->id)->update(['disk' => 's3']);
    $homeFp = $service->fingerprint($gallery, 'all');
    \Illuminate\Support\Facades\DB::table('photos')->where('id', $photo->id)->update(['disk' => 'r2']);

    $zipPath = "galleries/{$gallery->id}/archives/x.zip";
    Storage::disk('r2')->put($zipPath, 'zip');
    $zip = \App\Models\GalleryArchive::factory()->create([
        'gallery_id' => $gallery->id, 'team_id' => $gallery->team_id, 'variant' => 'all', 'status' => 'ready',
        'disk' => 'r2', 'path' => $zipPath, 'fingerprint' => $service->fingerprint($gallery, 'all'),
        'expires_at' => now()->addDays(90),
    ]);
    $rebuild = \App\Models\GalleryArchive::factory()->create([
        'gallery_id' => $gallery->id, 'team_id' => $gallery->team_id, 'variant' => 'all', 'status' => 'building',
        'disk' => 's3', 'path' => null, 'fingerprint' => $homeFp,
    ]);

    $this->artisan('galleries:tier', ['gallery' => [$gallery->id], '--to' => 'home'])->assertSuccessful();

    expect($zip->fresh()->fingerprint)->toBe($homeFp)
        ->and($zip->fresh()->disk)->toBe('s3')
        ->and(\App\Models\GalleryArchive::find($rebuild->id))->toBeNull();
});
