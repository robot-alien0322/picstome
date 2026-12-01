<?php

use App\Providers\AppServiceProvider;

return [
    AppServiceProvider::class,
    App\Providers\GallerySetsServiceProvider::class, // Eugene fork: gallery sets
    App\Providers\GalleryFoldersServiceProvider::class, // Eugene fork: gallery folders
    App\Providers\GalleryShortLinksServiceProvider::class, // Eugene fork: short links
    App\Providers\GalleryActivityServiceProvider::class, // Eugene fork: activity + download emails
    App\Providers\R2TieringServiceProvider::class, // Eugene fork: R2 tiering schedule
    App\Providers\PrintStoreServiceProvider::class, // Eugene fork: print store (Prodigi)
];
