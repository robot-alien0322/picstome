<?php

use App\Http\Middleware\PasswordProtectGallery;
use Illuminate\Support\Facades\Route;

// Print store (Eugene fork)
Route::livewire('/settings/prints', 'pages::settings.prints')->name('settings.prints')->middleware(['auth', 'verified']);

// Client side: order prints from a shared gallery
Route::livewire('/shares/{gallery:ulid}/prints/cart', 'pages::shares.prints.cart')->name('shares.prints.cart')->middleware([PasswordProtectGallery::class]);
Route::livewire('/shares/{gallery:ulid}/prints/orders/{order:ulid}', 'pages::shares.prints.order')->name('shares.prints.order')->middleware([PasswordProtectGallery::class])->withoutScopedBindings();
Route::livewire('/shares/{gallery:ulid}/prints/photos/{photo}', 'pages::shares.prints.photo')->name('shares.prints.photo')->middleware([PasswordProtectGallery::class]);
